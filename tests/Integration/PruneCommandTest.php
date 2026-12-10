<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler\MultiHostSchedule;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ActionEventProbe;

/**
 * messenger:insight:prune: retention run without options (exit 0), invalid input before any change (exit 2), the
 * confirmation of a manual deletion and its evaluation with --no-interaction, a time-budget end as success, the JSON
 * output, and the separate audited mode for orphaned task pauses.
 *
 * Proves [test-plan/TM-78, TM-80, TM-85]
 */
#[Group('scheduler')]
final class PruneCommandTest extends InsightTestCase
{
    use JournalRows;

    protected function tearDown(): void
    {
        ActionEventProbe::reset();
        MultiHostSchedule::reset();
        parent::tearDown();
    }

    public function testTheRetentionRunNeedsNoConfirmationAndSeparatesMutationAndAudit(): void
    {
        $this->boot();
        $this->record(new \DateTimeImmutable('-20 days'), label: 'old');
        $this->record(new \DateTimeImmutable('-1 day'), label: 'young');

        $tester = $this->command(['--batch-size' => '5000', '--max-runtime' => '120']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('prune: success (pruned)', $tester->getDisplay());
        self::assertStringContainsString('executions deleted: 1 (handled 1)', $tester->getDisplay());
        self::assertMatchesRegularExpression('/audit: success \([0-9a-f-]{36}\)/', $tester->getDisplay());
        self::assertSame(['young'], $this->labels());
    }

    public function testInvalidInputIsRejectedWithExitCodeTwoAndChangesNothing(): void
    {
        $this->boot();
        $this->record(new \DateTimeImmutable('-20 days'), label: 'old');
        foreach ([
            ['--older-than' => '5min'],
            ['--older-than' => '10m5'],
            ['--outcome' => ['done']],
            ['--execution-mode' => 'parallel'],
            ['--audit-only' => true, '--class' => ['App\\A']],
            ['--audit-only' => true, '--execution-only' => true],
            ['--batch-size' => '20001'],
            ['--batch-size' => '-5'],
            ['--keep-per-task' => '3', '--ignore-keep-per-task' => true],
            ['--tag' => ['Upper']],
            ['--tag' => ['billing'], '--not-tag' => ['billing']],
            ['--orphans' => true, '--exclude-schedules' => true],
            ['--orphan-pauses' => true, '--older-than' => '2d'],
            ['--format' => 'xml'],
            ['--actor' => "bad\x01actor"],
        ] as $input) {
            $tester = $this->command($input + ['--actor' => 'cli:test']);
            self::assertSame(2, $tester->getStatusCode(), json_encode($input, \JSON_THROW_ON_ERROR).': '.$tester->getDisplay());
        }
        self::assertSame(['old'], $this->labels());
        self::assertSame(0, $this->tableRows('messenger_audit'), 'a refusal writes no audit entry');
    }

    public function testAManualDeletionAsksAndNoInteractionRunsItDeliberately(): void
    {
        $this->boot();
        $this->record(new \DateTimeImmutable('-3 hours'), label: 'recent');

        $declined = $this->command(['--older-than' => '2h'], ['no'], interactive: true);
        self::assertSame(1, $declined->getStatusCode());
        self::assertStringContainsString('aborted, nothing was deleted', $declined->getDisplay());
        self::assertSame(['recent'], $this->labels());

        $dry = $this->command(['--older-than' => '2h', '--dry-run' => true, '--format' => 'json'], interactive: true);
        self::assertSame(0, $dry->getStatusCode(), 'a dry run never asks');
        $data = json_decode($dry->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));
        self::assertSame(['dry_run', true, 1, null], [$data['reason'] ?? null, $data['dry_run'] ?? null, $data['executions_total'] ?? null, \array_key_exists('audit_status', $data) ? $data['audit_status'] : 'missing'], 'no audit entry for a dry run');

        $confirmed = $this->command(['--older-than' => '2h'], ['yes'], interactive: true);
        self::assertSame(0, $confirmed->getStatusCode(), $confirmed->getDisplay());
        self::assertSame([], $this->labels());

        $this->record(new \DateTimeImmutable('-3 hours'), label: 'recent2');
        $unattended = $this->command(['--older-than' => '2h']);
        self::assertSame(0, $unattended->getStatusCode(), '--no-interaction: the deliberate unattended run');
        self::assertSame([], $this->labels());
    }

    public function testOrphanedTaskPausesAreRemovedOnlyInTheirOwnAuditedMode(): void
    {
        $this->boot();
        $store = $this->service('mi_test.scheduler.pause_store');
        \assert($store instanceof PauseStore);
        foreach ([['mi_mh', 'removed', '-40 days'], ['mi_mh', 'removed-recent', '-5 days'], ['mi_mh', null, '-40 days'], ['mi_main', 'gone', '-40 days'], ['mi_unregistered', 'x', '-40 days']] as [$schedule, $task, $age]) {
            $store->pause($schedule, $task, 'cli:test', null, null);
            $this->journalConnection()->executeStatement('UPDATE messenger_schedule_pause SET paused_at = ? WHERE scope_key = ?', [new \DateTimeImmutable($age), PauseStore::scopeKey($schedule, $task)], ['vivace_insight_datetime_ms', 'string']);
        }

        $dry = $this->command(['--orphan-pauses' => true, '--dry-run' => true]);
        self::assertSame(0, $dry->getStatusCode());
        self::assertStringContainsString('orphan pauses (dry run): 1 - mi_mh#removed', $dry->getDisplay());
        self::assertSame(5, $this->pauses());

        $run = $this->command(['--orphan-pauses' => true, '--reason' => 'cleanup']);
        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        self::assertStringContainsString('orphan pauses: success (orphans_resumed)', $run->getDisplay());
        self::assertSame(4, $this->pauses(), 'only the proven orphan; the schedule pause, the young pause, the provider uncertainty and the unregistered schedule stay');
        self::assertSame('orphan_pause_cleanup', $this->journalConnection()->fetchOne('SELECT action FROM messenger_audit'));

        $none = $this->command(['--orphan-pauses' => true]);
        self::assertSame(0, $none->getStatusCode());
        self::assertStringContainsString('not_found (no_orphan_pauses)', $none->getDisplay());
    }

    public function testAnOrphanPauseStaysWhenTheDefinitionIsNoLongerAProofUnderTheLock(): void
    {
        $this->boot();
        $store = $this->service('mi_test.scheduler.pause_store');
        \assert($store instanceof PauseStore);
        $store->pause('mi_mh', 'removed', 'cli:test', null, null);
        $this->journalConnection()->executeStatement('UPDATE messenger_schedule_pause SET paused_at = ? WHERE scope_key = ?', [new \DateTimeImmutable('-40 days'), PauseStore::scopeKey('mi_mh', 'removed')], ['vivace_insight_datetime_ms', 'string']);
        $manager = $this->service('mi_test.scheduler.pause_manager');
        \assert($manager instanceof PauseManager);

        // classified as an orphan of the static definition; under the lock the definition is dynamic, unresolvable or
        // contains the task again
        foreach (['dynamic', 'failing', 'readded'] as $later) {
            MultiHostSchedule::reset();
            MultiHostSchedule::$laterDefinition = $later;
            $result = $manager->resumeOrphans(new ActionContext('cli:test', ActionSource::Cli), 30 * 86400);
            MultiHostSchedule::reset();

            $items = \is_array($result->details['items'] ?? null) ? $result->details['items'] : [];
            self::assertSame([ActionStatus::Failed, [['schedule' => 'mi_mh', 'task' => 'removed', 'status' => 'failed', 'reason' => 'not_orphaned']]], [$result->status, $items], $later);
            self::assertSame(1, $this->pauses(), 'the pause stays: '.$later);
        }
    }

    public function testTheOrphanModesNeedTheSchedulerIntegration(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['enabled' => false]]]);
        self::assertSame(2, $this->command(['--orphan-pauses' => true])->getStatusCode());
        self::assertSame(2, $this->command(['--orphans' => true])->getStatusCode());
        self::assertSame(0, $this->command([])->getStatusCode(), 'the retention works without the scheduler');
    }

    private function boot(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $answers
     */
    private function command(array $input, array $answers = [], bool $interactive = false): CommandTester
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:insight:prune'));
        $tester->setInputs($answers);
        $tester->execute($input, ['interactive' => $interactive]);

        return $tester;
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        $labels = array_map(static fn (mixed $l): string => \is_string($l) ? $l : '', $this->journalConnection()->fetchFirstColumn('SELECT label FROM messenger_execution'));
        sort($labels);

        return $labels;
    }

    private function pauses(): int
    {
        return $this->tableRows('messenger_schedule_pause');
    }

    private function tableRows(string $table): int
    {
        $value = $this->journalConnection()->fetchOne('SELECT COUNT(*) FROM '.$table);

        return is_numeric($value) ? (int) $value : self::fail('not a count');
    }
}
