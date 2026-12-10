<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Retention\Duration;
use Vivace\MessengerInsightBundle\Retention\InvalidPruneRequest;
use Vivace\MessengerInsightBundle\Retention\JournalPruner;
use Vivace\MessengerInsightBundle\Retention\PruneRequest;
use Vivace\MessengerInsightBundle\Retention\PruneResult;
use Vivace\MessengerInsightBundle\Retention\PruneScope;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;

/**
 * Enforces the configured outcome and audit retention (without options, e.g. from a daily cron job) or prunes
 * selected executions through JournalPruner (lock, audit-first, batches, soft time budget). A manual deletion asks for
 * a confirmation in an interactive terminal; with --no-interaction it runs as requested. --orphan-pauses is a separate
 * mode that removes orphaned task pauses. Exit codes: 0 success (also when the time budget ended the run: the next
 * run continues), 1 failed or partial run or declined confirmation, 2 invalid input or configuration.
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight:prune', description: 'Enforce the journal and audit retention or prune selected executions (audited)')]
final class PruneCommand extends Command
{
    use InvalidInputExitCode;

    private const array LIST_OPTIONS = ['outcome', 'class', 'transport', 'tag', 'not-tag', 'application-version'];
    private const array VALUE_OPTIONS = ['older-than', 'keep-per-task', 'execution-mode', 'batch-size', 'max-runtime'];
    private const array FLAGS = ['exclude-schedules', 'ignore-keep-per-task', 'orphans', 'audit-only', 'execution-only'];

    /**
     * @param array{orphan_min_age: int} $retention the effective retention configuration (seconds)
     */
    public function __construct(
        private readonly JournalPruner $pruner,
        private readonly ?PauseManager $pauses,
        private readonly array $retention,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Age limit for the selected executions (15s, 5min, 2h, 14d, 2w, 3m; at least 1h); with --audit-only for the audit entries')
            ->addOption('outcome', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Outcome: handled, retrying, failed or skipped (repeatable)')
            ->addOption('class', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact message class (repeatable)')
            ->addOption('transport', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Transport name, "-" for executions without a transport (repeatable)')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tag that must match hierarchically (repeatable; all must match)')
            ->addOption('not-tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tag that must not match (repeatable)')
            ->addOption('exclude-schedules', null, InputOption::VALUE_NONE, 'Exclude scheduler executions (scheduler fields and the reserved tag "schedule")')
            ->addOption('keep-per-task', null, InputOption::VALUE_REQUIRED, 'Newest runs kept per scheduler task (default: retention.keep_per_task)')
            ->addOption('ignore-keep-per-task', null, InputOption::VALUE_NONE, 'Delete also the protected newest runs of every task')
            ->addOption('orphans', null, InputOption::VALUE_NONE, 'Only the history of tasks proven absent from their resolved schedule (minimum age retention.orphan_min_age)')
            ->addOption('execution-mode', null, InputOption::VALUE_REQUIRED, 'sync or async')
            ->addOption('application-version', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Deployment version (repeatable)')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows per batch, deleted in statements of at most 1000 ids (default: prune.batch_size)')
            ->addOption('max-runtime', null, InputOption::VALUE_REQUIRED, 'Soft time budget in seconds (default: prune.max_runtime)')
            ->addOption('audit-only', null, InputOption::VALUE_NONE, 'Only the audit retention')
            ->addOption('execution-only', null, InputOption::VALUE_NONE, 'Only executions')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what the rules would delete now; nothing is changed and no audit entry is written')
            ->addOption('orphan-pauses', null, InputOption::VALUE_NONE, 'Separate mode: remove orphaned task pauses (audited; combinable only with --dry-run)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason (audit)')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor identifier (audit); default cli:<user>');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if ('text' !== $format && 'json' !== $format) {
            return self::invalid($output, 'format', 'invalid_value');
        }
        try {
            $context = ScheduleCommandSupport::context($input);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::INVALID;
        }
        if (true === $input->getOption('orphan-pauses')) {
            return $this->orphanPauses($input, $output, $format, $context);
        }
        try {
            $request = $this->request($input);
        } catch (InvalidPruneRequest $e) {
            return self::invalid($output, $e->option, $e->reason);
        }
        if ($request->isManual() && !$request->dryRun && $input->isInteractive()
            && !(new SymfonyStyle($input, $output))->confirm('Delete the selected journal data? This cannot be undone.', false)) {
            $output->writeln('prune: aborted, nothing was deleted');

            return Command::FAILURE;
        }
        try {
            $result = $this->pruner->prune($request, $context);
        } catch (InvalidPruneRequest $e) {
            return self::invalid($output, $e->option, $e->reason);
        }
        'json' === $format ? self::json($output, self::data($result)) : self::text($output, $result);

        return $result->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }

    private function orphanPauses(InputInterface $input, OutputInterface $output, string $format, ActionContext $context): int
    {
        foreach (self::LIST_OPTIONS as $option) {
            if ([] !== $input->getOption($option)) {
                return self::invalid($output, 'orphan-pauses', 'contradicting_options');
            }
        }
        foreach ([...self::VALUE_OPTIONS, ...self::FLAGS] as $option) {
            if (null !== $input->getOption($option) && false !== $input->getOption($option)) {
                return self::invalid($output, 'orphan-pauses', 'contradicting_options');
            }
        }
        if (null === $this->pauses) {
            return self::invalid($output, 'orphan-pauses', 'scheduler_unavailable');
        }
        if (true === $input->getOption('dry-run')) {
            try {
                $orphans = $this->pauses->orphanPauses($this->retention['orphan_min_age']);
            } catch (\Throwable) {
                $output->writeln('<error>orphan pauses: failed (pause_store_unavailable)</error>');

                return Command::FAILURE;
            }
            $items = array_map(static fn ($p): array => ['schedule' => $p->scheduleName, 'task' => $p->taskId], $orphans);
            'json' === $format
                ? self::json($output, ['mode' => 'orphan_pauses', 'dry_run' => true, 'orphan_pauses' => $items])
                : $output->writeln(\sprintf('orphan pauses (dry run): %d%s', \count($items), [] === $items ? '' : ' - '.implode(', ', array_map(static fn (array $i): string => $i['schedule'].'#'.$i['task'], $items))));

            return Command::SUCCESS;
        }
        if ($input->isInteractive() && !(new SymfonyStyle($input, $output))->confirm('Remove the orphaned task pauses?', false)) {
            $output->writeln('orphan pauses: aborted, nothing was removed');

            return Command::FAILURE;
        }
        $result = $this->pauses->resumeOrphans($context, $this->retention['orphan_min_age']);
        if ('json' === $format) {
            self::json($output, ['mode' => 'orphan_pauses', 'status' => $result->status->value, 'reason' => $result->reason, 'action_id' => $result->actionId, 'audit_status' => $result->auditStatus] + $result->details);
        } else {
            ScheduleCommandSupport::print($output, 'orphan pauses', $result);
        }

        return ActionStatus::Success === $result->status || ActionStatus::NotFound === $result->status ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @throws InvalidPruneRequest
     */
    private function request(InputInterface $input): PruneRequest
    {
        $outcomes = [];
        foreach (self::strings($input, 'outcome') as $value) {
            $outcomes[] = Outcome::tryFrom($value) ?? throw new InvalidPruneRequest('outcome', 'invalid_value');
        }
        $mode = $input->getOption('execution-mode');
        if (null !== $mode && (!\is_string($mode) || null === ExecutionMode::tryFrom($mode))) {
            throw new InvalidPruneRequest('execution-mode', 'invalid_value');
        }
        $audit = true === $input->getOption('audit-only');
        $execution = true === $input->getOption('execution-only');
        if ($audit && $execution) {
            throw new InvalidPruneRequest('audit-only', 'contradicting_options');
        }

        return new PruneRequest(
            self::duration($input, 'older-than'),
            $outcomes,
            self::strings($input, 'class'),
            self::strings($input, 'transport'),
            self::strings($input, 'tag'),
            self::strings($input, 'not-tag'),
            true === $input->getOption('exclude-schedules'),
            self::integer($input, 'keep-per-task'),
            true === $input->getOption('ignore-keep-per-task'),
            true === $input->getOption('orphans'),
            \is_string($mode) ? ExecutionMode::from($mode) : null,
            self::strings($input, 'application-version'),
            self::integer($input, 'batch-size'),
            self::integer($input, 'max-runtime'),
            $audit ? PruneScope::Audit : ($execution ? PruneScope::Executions : PruneScope::All),
            true === $input->getOption('dry-run'),
        );
    }

    /**
     * @return list<string>
     */
    private static function strings(InputInterface $input, string $option): array
    {
        $values = $input->getOption($option);
        if (!\is_array($values)) {
            return [];
        }
        $strings = [];
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new InvalidPruneRequest($option, 'invalid_value');
            }
            $strings[] = $value;
        }

        return $strings;
    }

    private static function integer(InputInterface $input, string $option): ?int
    {
        $value = $input->getOption($option);
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || 1 !== preg_match('/^\d{1,9}$/D', $value)) {
            throw new InvalidPruneRequest($option, 'invalid_value');
        }

        return (int) $value;
    }

    private static function duration(InputInterface $input, string $option): ?int
    {
        $value = $input->getOption($option);
        if (null === $value) {
            return null;
        }

        return (\is_string($value) ? Duration::seconds($value) : null) ?? throw new InvalidPruneRequest($option, 'invalid_duration');
    }

    private static function invalid(OutputInterface $output, string $option, string $reason): int
    {
        $output->writeln(\sprintf('<error>Invalid option --%s: %s. Nothing was deleted.</error>', $option, $reason));

        return Command::INVALID;
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(PruneResult $result): array
    {
        return [
            'status' => $result->status->value,
            'reason' => $result->reason,
            'dry_run' => $result->dryRun,
            'complete' => $result->complete,
            'executions' => (object) $result->executions,
            'executions_total' => $result->executionsTotal(),
            'audit' => $result->audit,
            'batches' => $result->batches,
            'protected_runs' => $result->protectedRuns,
            'protected_executions' => $result->protectedExecutions,
            'orphan_tasks' => $result->orphanTasks,
            'duration_ms' => $result->durationMs,
            'action_id' => $result->actionId,
            'audit_status' => $result->auditStatus,
        ] + $result->details;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(OutputInterface $output, array $data): void
    {
        $output->writeln(json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    private static function text(OutputInterface $output, PruneResult $result): void
    {
        $output->writeln(\sprintf('prune%s: %s (%s)', $result->dryRun ? ' (dry run)' : '', $result->status->value, $result->reason));
        $verb = $result->dryRun ? 'would delete' : 'deleted';
        $per = [];
        foreach ($result->executions as $outcome => $count) {
            $per[] = $outcome.' '.$count;
        }
        $output->writeln(\sprintf('executions %s: %d%s', $verb, $result->executionsTotal(), [] === $per ? '' : ' ('.implode(', ', $per).')'));
        $output->writeln(\sprintf('audit entries %s: %d', $verb, $result->audit));
        $output->writeln(\sprintf('batches: %d, duration: %d ms', $result->batches, $result->durationMs));
        if ($result->protectedRuns > 0 || $result->protectedExecutions > 0) {
            $output->writeln(\sprintf('protected: %d runs, %d matching executions kept', $result->protectedRuns, $result->protectedExecutions));
        }
        if ([] !== $result->orphanTasks) {
            $output->writeln('orphaned tasks: '.implode(', ', array_map(static fn (array $t): string => $t['schedule'].'#'.($t['task'] ?? '-'), $result->orphanTasks)));
        }
        if (!$result->complete) {
            $output->writeln($result->isSuccessful()
                ? 'complete: no - the time budget was reached; the next run continues with the remaining data'
                : 'complete: no - the run stopped; only the counted rows were deleted, nothing is repeated automatically');
        }
        if ($result->dryRun) {
            $output->writeln('nothing was changed; a later run may delete a different set');
        }
        if (null !== $result->actionId) {
            $output->writeln(\sprintf('audit: %s (%s)', $result->auditStatus ?? 'none', $result->actionId));
        }
        if (isset($result->details['error_class']) && \is_string($result->details['error_class'])) {
            $output->writeln('error: '.$result->details['error_class']);
        }
    }
}
