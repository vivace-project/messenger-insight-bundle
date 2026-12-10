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
use Vivace\MessengerInsightBundle\Scheduling\PauseRow;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleView;
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;
use Vivace\MessengerInsightBundle\Scheduling\TaskView;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Schedules, tasks, pause state, next regular run dates and the last observed runs. The next dates are neither the
 * native catch-up queue nor a guarantee; unknown triggers are shown as unknown, jitter as a span, dates with their
 * offset. No message factory and no dynamic provider is called; the providers' getSchedule() is.
 *
 * @phpstan-type PauseData array{schedule: string, task: ?string, active: bool, state: string, paused_at: string, paused_by: string, reason: ?string, resume_at: ?string, skipped_count: int, last_skipped_at: ?string}
 * @phpstan-type TaskData array{id: string, id_source: string, native_id: string, explicit_id_invalid: bool, ambiguous: bool, provider: string, message_classes: list<string>, transports: list<string>, trigger: string, timezone: ?string, excluded: bool, next_runs: array{state: string, reason: ?string, jitter_seconds: ?int, dates: list<string>}, pause: ?PauseData, trigger_capability: ?string, last_runs: list<array{run_id: string, status: string, manual: bool}>}
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight:schedule:list', description: 'List schedules, tasks, pauses and next runs')]
final class ScheduleListCommand extends Command
{
    use InvalidInputExitCode;

    private const int LAST_RUNS = 5;

    public function __construct(
        private readonly ScheduleInspector $inspector,
        private readonly ScheduleHistoryProvider $history,
        private readonly ?TaskTrigger $trigger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('paused', null, InputOption::VALUE_NONE, 'Only schedules and tasks with an active pause')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if ('text' !== $format && 'json' !== $format) {
            $output->writeln('<error>--format must be text or json.</error>');

            return Command::INVALID;
        }
        $onlyPaused = true === $input->getOption('paused');
        $now = Time::now();
        $schedules = [];
        $known = true;
        foreach ($this->inspector->inspect() as $view) {
            $known = $known && $view->pausesKnown;
            $data = $this->schedule($view, $now, $onlyPaused);
            if (null !== $data) {
                $schedules[] = $data;
            }
        }
        $unregistered = array_map(fn (PauseRow $row): array => $this->pause($row, $now), $this->inspector->unregisteredPauses());
        if ('json' === $format) {
            $output->writeln(json_encode(['pause_state' => $known ? 'known' : 'unknown', 'schedules' => $schedules, 'pauses_of_unregistered_schedules' => $unregistered], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return $known ? Command::SUCCESS : Command::FAILURE;
        }
        $output->writeln('Next regular dates are no guarantee and not the native catch-up queue; runs are observed with unknown completeness.');
        if (!$known) {
            // a partial result: no pause is shown because none could be read, not because none exists
            $output->writeln('<error>Pause state unknown: the pause store is unavailable.</error>');
        }
        foreach ($schedules as $schedule) {
            $output->writeln('');
            $output->writeln(\sprintf('<info>%s</info> [%s] receiver %s, stateful %s, lock %s%s', $schedule['name'], $schedule['status'], $schedule['receiver'] ?? '-', $schedule['stateful'] ? 'yes' : 'no', $schedule['locked'] ? 'yes' : 'no', null === $schedule['pause'] ? '' : ', PAUSED ('.$schedule['pause']['state'].')'));
            foreach ($schedule['tasks'] as $task) {
                $output->writeln(\sprintf('  %s (%s)%s%s %s', $task['id'], $task['id_source'], $task['ambiguous'] ? ' AMBIGUOUS' : '', null === $task['pause'] ? '' : ' PAUSED', $task['trigger']));
                $next = 'unknown' === $task['next_runs']['state'] ? 'unknown ('.$task['next_runs']['reason'].')' : implode(', ', $task['next_runs']['dates']).(null === $task['next_runs']['jitter_seconds'] ? '' : ' (+ up to '.$task['next_runs']['jitter_seconds'].' s jitter)');
                $output->writeln('    next: '.$next);
                $output->writeln(\sprintf('    trigger: %s; last runs: %s', $task['trigger_capability'] ?? '-', [] === $task['last_runs'] ? '-' : implode(' ', array_map(static fn (array $r): string => $r['status'], $task['last_runs']))));
            }
            foreach ($schedule['orphan_pauses'] as $orphan) {
                $output->writeln('  pause of a task not in the current definition: '.$orphan);
            }
        }
        foreach ($unregistered as $pause) {
            $output->writeln(\sprintf('pause of an unregistered schedule: %s%s', $pause['schedule'], null === $pause['task'] ? '' : ' / '.$pause['task']));
        }

        return $known ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return ?array{name: string, status: string, error_class: ?string, receiver: ?string, stateful: bool, locked: bool, pause: ?PauseData, tasks: list<TaskData>, orphan_pauses: list<string>}
     */
    private function schedule(ScheduleView $view, \DateTimeImmutable $now, bool $onlyPaused): ?array
    {
        $pauses = [];
        foreach ($view->pauses as $pause) {
            $pauses[$pause->taskId ?? ''] = $pause;
        }
        $schedulePause = isset($pauses['']) ? $this->pause($pauses[''], $now) : null;
        $tasks = [];
        foreach ($view->tasks as $task) {
            $pause = isset($pauses[$task->id]) ? $this->pause($pauses[$task->id], $now) : null;
            if ($onlyPaused && !($pause['active'] ?? false) && !($schedulePause['active'] ?? false)) {
                continue;
            }
            $tasks[] = $this->task($view, $task, $pause);
        }
        if ($onlyPaused && [] === $tasks && !($schedulePause['active'] ?? false)) {
            return null;
        }

        return [
            'name' => $view->name,
            'status' => $view->status,
            'error_class' => $view->errorClass,
            'receiver' => $view->receiver,
            'stateful' => $view->stateful,
            'locked' => $view->locked,
            'pause' => $schedulePause,
            'tasks' => $tasks,
            'orphan_pauses' => $view->orphanPauses,
        ];
    }

    /**
     * @param ?PauseData $pause
     *
     * @return TaskData
     */
    private function task(ScheduleView $schedule, TaskView $task, ?array $pause): array
    {
        try {
            $runs = array_map(static fn ($run): array => ['run_id' => $run->runId, 'status' => $run->status, 'manual' => $run->manual], $this->history->runs($schedule->name, $task->id, self::LAST_RUNS));
        } catch (\Throwable) {
            $runs = [];
        }
        $capability = null;
        if (null !== $this->trigger) {
            // from the inspected view: no further getSchedule() call per task
            $base = $this->trigger->baseCapability();
            $result = $base->isSupported() ? $this->trigger->taskCapability($task) : $base;
            $capability = $result->isSupported() ? 'available' : $result->state.' ('.($result->reason ?? '-').')';
        }

        return [
            'id' => $task->id,
            'id_source' => $task->idSource,
            'native_id' => $task->nativeId,
            'explicit_id_invalid' => $task->explicitIdInvalid,
            'ambiguous' => $task->ambiguous,
            'provider' => $task->provider,
            'message_classes' => $task->messageClasses,
            'transports' => $task->transports,
            'trigger' => $task->trigger,
            'timezone' => $task->timezone,
            'excluded' => $task->excluded,
            'next_runs' => ['state' => $task->nextRunsState, 'reason' => $task->nextRunsReason, 'jitter_seconds' => $task->jitterSeconds, 'dates' => array_map(static fn (\DateTimeImmutable $date): string => $date->format(\DATE_ATOM), $task->nextRuns)],
            'pause' => $pause,
            'trigger_capability' => $capability,
            'last_runs' => $runs,
        ];
    }

    /**
     * @return PauseData
     */
    private function pause(PauseRow $row, \DateTimeImmutable $now): array
    {
        return [
            'schedule' => $row->scheduleName,
            'task' => $row->taskId,
            'active' => $row->isActive($now),
            'state' => $row->isActive($now) ? 'active' : 'expired',
            'paused_at' => $row->pausedAt->format(\DATE_ATOM),
            'paused_by' => $row->pausedBy,
            'reason' => $row->reason,
            'resume_at' => $row->resumeAt?->format(\DATE_ATOM),
            'skipped_count' => $row->skippedCount,
            'last_skipped_at' => $row->lastSkippedAt?->format(\DATE_ATOM),
        ];
    }
}
