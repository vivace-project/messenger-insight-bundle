<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\JournalPrunedEvent;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Retention\InvalidPruneRequest;
use Vivace\MessengerInsightBundle\Retention\JournalPruner;
use Vivace\MessengerInsightBundle\Retention\PruneRequest;
use Vivace\MessengerInsightBundle\Retention\PruneScope;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Tests\Support\ExecutionRows;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ActionEventProbe;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ControllableLockStore;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\RecordingConnection;

/**
 * Retention and manual pruning through JournalPruner: the configured outcome and audit retention, the filter logic
 * (OR within a filter, AND between filters, hierarchical tags), complete scheduler runs protected by their trigger time,
 * conservative orphan classification, the strictly non-mutating dry run, audit-first, the global lock, a lost lock,
 * the soft time budget and the audit entry of the running prune.
 *
 * Proves [test-plan/TM-78, TM-79, TM-80, TM-84]
 */
#[Group('scheduler')]
final class JournalPrunerTest extends InsightTestCase
{
    use JournalRows;

    protected function tearDown(): void
    {
        AuditFaultConnection::reset();
        ActionEventProbe::reset();
        ControllableLockStore::reset();
        parent::tearDown();
    }

    public function testWithoutOptionsTheConfiguredOutcomeAndAuditRetentionIsEnforced(): void
    {
        $this->boot();
        foreach ([[Outcome::Handled, 15, 13], [Outcome::Retrying, 31, 29], [Outcome::Failed, 91, 89], [Outcome::Skipped, 8, 6]] as [$outcome, $old, $young]) {
            foreach ([$old, $young] as $days) {
                $this->record(new \DateTimeImmutable('-'.$days.' days'), $outcome, label: $outcome->value.'-'.$days, attempt: Outcome::Skipped === $outcome ? null : 1, skipReason: Outcome::Skipped === $outcome ? 'inbox_duplicate' : null);
            }
        }
        $this->audit('old', '-400 days');
        $this->audit('young', '-300 days');
        ActionEventProbe::$fail = true; // a failing listener changes neither the deletions nor the audit entry

        $result = $this->pruner()->prune(new PruneRequest(), $this->context());

        self::assertSame([ActionStatus::Success, 'pruned', true], [$result->status, $result->reason, $result->complete]);
        self::assertSame(['handled' => 1, 'retrying' => 1, 'failed' => 1, 'skipped' => 1], $result->executions);
        self::assertSame(['failed-89', 'handled-13', 'retrying-29', 'skipped-6'], $this->labels());
        self::assertSame(1, $result->audit);
        self::assertSame(['journal_prune', 'young'], $this->auditActions(), 'the old entry is gone, the prune entry stays');
        self::assertSame('success', $result->auditStatus);
        $details = $this->auditDetails((string) $result->actionId);
        $counts = $details['executions'] ?? null;
        \assert(\is_array($counts));
        ksort($counts); // a stored JSON object keeps no key order (MySQL sorts its keys)
        self::assertSame(['failed' => 1, 'handled' => 1, 'retrying' => 1, 'skipped' => 1], $counts, 'summed counts, no rows');
        self::assertArrayNotHasKey('items', $details);
        $events = array_values(array_filter(ActionEventProbe::$events, static fn (object $e): bool => $e instanceof JournalPrunedEvent || $e instanceof AdministrativeActionCompletedEvent));
        self::assertCount(2, $events);
        self::assertInstanceOf(JournalPrunedEvent::class, $events[0]);
        self::assertSame([$result->actionId, 'success', 1, 'success'], [$events[0]->actionId, $events[0]->status, $events[0]->audit, $events[0]->auditStatus]);
        self::assertInstanceOf(AdministrativeActionCompletedEvent::class, $events[1]);
        self::assertSame(['journal_prune', 4], [$events[1]->action, $events[1]->counts['executions'] ?? null]);
    }

    public function testFiltersCombineWithOrAndAndAndNeverDeleteAuditEntries(): void
    {
        $this->boot();
        $at = new \DateTimeImmutable('-3 days');
        $this->record($at, label: 'a', messageClass: 'App\\A', tags: ['billing', 'billing:invoice']);
        $this->record($at, label: 'b', messageClass: 'App\\A', tags: ['billing'], transport: '');
        $this->record($at, Outcome::Failed, label: 'c', messageClass: 'App\\B', tags: ['billing']);
        $this->record($at, label: 'd', messageClass: 'App\\C', tags: ['mail'], version: '2.0');
        $this->record($at, label: 'e', messageClass: 'App\\C', tags: ['schedule', 'schedule:x']);
        $this->record($at, label: 'f', messageClass: 'App\\C', schedule: 'other', task: 't');
        $this->record(new \DateTimeImmutable('-30 minutes'), label: 'young', messageClass: 'App\\A', tags: ['billing']);
        $this->audit('old', '-400 days');
        $count = fn (PruneRequest $r): int => $this->pruner()->prune($r, $this->context())->executionsTotal();

        self::assertSame(3, $count(new PruneRequest(3600, tags: ['billing'], dryRun: true)), 'hierarchical: billing matches billing:invoice; the young row is protected by the age');
        self::assertSame(1, $count(new PruneRequest(3600, tags: ['billing', 'billing:invoice'], dryRun: true)), 'every --tag must match');
        self::assertSame(2, $count(new PruneRequest(3600, tags: ['billing'], notTags: ['billing:invoice'], dryRun: true)), 'no --not-tag may match');
        self::assertSame(5, $count(new PruneRequest(3600, classes: ['App\\A', 'App\\C'], dryRun: true)), 'several values of one filter: OR');
        self::assertSame(1, $count(new PruneRequest(3600, classes: ['App\\A', 'App\\B'], outcomes: [Outcome::Failed], dryRun: true)), 'different filters: AND');
        self::assertSame(1, $count(new PruneRequest(3600, transports: ['-'], dryRun: true)), 'without a transport');
        self::assertSame(1, $count(new PruneRequest(3600, executionMode: ExecutionMode::Sync, dryRun: true)));
        self::assertSame(1, $count(new PruneRequest(3600, applicationVersions: ['2.0'], dryRun: true)));
        self::assertSame(1, $count(new PruneRequest(3600, classes: ['App\\C'], excludeSchedules: true, dryRun: true)), 'the reserved tag and the scheduler fields');
        self::assertSame(0, $count(new PruneRequest(3600, tags: ['bill'], dryRun: true)), 'a prefix of a segment is no hierarchical match');

        $result = $this->pruner()->prune(new PruneRequest(3600, classes: ['App\\A'], tags: ['billing'], notTags: ['billing:invoice']), $this->context());
        self::assertSame([ActionStatus::Success, ['handled' => 1], 0], [$result->status, $result->executions, $result->audit]);
        self::assertSame(['a', 'c', 'd', 'e', 'f', 'young'], $this->labels());
        self::assertContains('old', $this->auditActions(), 'an execution filter never deletes audit entries');
    }

    public function testTheNewestRunsOfEveryTaskStayCompleteOrderedByTheirTrigger(): void
    {
        $this->boot();
        $runs = [];
        for ($i = 12; $i >= 1; --$i) {
            $run = Uuid::v7();
            $runs[$i] = $run;
            $trigger = new \DateTimeImmutable('-'.$i.' days');
            $this->record($trigger->modify('+1 minute'), Outcome::Retrying, label: 'run'.$i.'-1', run: $run, schedule: 'mi_mh', task: 'mh', triggeredAt: $trigger, tags: ['schedule']);
            $this->record($trigger->modify('+2 minutes'), Outcome::Failed, label: 'run'.$i.'-2', run: $run, schedule: 'mi_mh', task: 'mh', triggeredAt: $trigger, transport: 'async_b', tags: ['schedule']);
        }
        // the oldest run was retried recently: its trigger, not the last retry, decides
        $this->record(new \DateTimeImmutable('-2 hours'), label: 'run12-late', run: $runs[12], schedule: 'mi_mh', task: 'mh', triggeredAt: new \DateTimeImmutable('-12 days'), tags: ['schedule']);
        $this->record(new \DateTimeImmutable('-5 days'), label: 'without-run', schedule: 'mi_mh', task: 'mh');

        $filtered = $this->pruner()->prune(new PruneRequest(3600, outcomes: [Outcome::Failed]), $this->context());
        self::assertSame(['failed' => 2], $filtered->executions, 'a filter hitting part of a protected run deletes nothing of it');
        self::assertSame([10, 10], [$filtered->protectedRuns, $filtered->protectedExecutions]);

        $result = $this->pruner()->prune(new PruneRequest(3600), $this->context());
        self::assertSame(['handled' => 2, 'retrying' => 2], $result->executions, 'the rest of the two oldest runs and the row without a run');
        $left = $this->labels();
        self::assertCount(20, $left, 'ten complete runs');
        foreach (range(1, 10) as $i) {
            self::assertContains('run'.$i.'-1', $left);
            self::assertContains('run'.$i.'-2', $left);
        }

        $all = $this->pruner()->prune(new PruneRequest(3600, ignoreKeepPerTask: true), $this->context());
        self::assertSame(20, $all->executionsTotal());
        self::assertSame([], $this->labels());
    }

    public function testEqualTriggerTimesAreOrderedByTheRunId(): void
    {
        $this->boot();
        $trigger = new \DateTimeImmutable('-3 days');
        $first = Uuid::v7();
        $second = Uuid::v7(); // generated later: the larger id
        $this->record($trigger, label: 'first', run: $first, schedule: 'mi_mh', task: 'mh', triggeredAt: $trigger);
        $this->record($trigger, label: 'second', run: $second, schedule: 'mi_mh', task: 'mh', triggeredAt: $trigger);
        $this->record($trigger, label: 'manual', run: Uuid::v7(), schedule: 'mi_mh', task: 'other', triggeredAt: $trigger, manual: true);

        $dry = $this->pruner()->prune(new PruneRequest(3600, keepPerTask: 1, dryRun: true), $this->context());
        self::assertSame([1, 2], [$dry->executionsTotal(), $dry->protectedRuns]);
        $this->pruner()->prune(new PruneRequest(3600, keepPerTask: 1), $this->context());
        self::assertSame(['manual', 'second'], $this->labels(), 'deterministic: the larger run id; manual runs count as runs of their task');
    }

    public function testOrphansAreOnlyTasksProvenAbsentFromAStaticDefinition(): void
    {
        $this->boot();
        $inspector = $this->service('mi_test.scheduler.inspector');
        \assert($inspector instanceof ScheduleInspector);
        self::assertTrue($inspector->schedule('mi_mh')->provesTaskAbsence(), 'resolved, static, unambiguous');
        self::assertFalse($inspector->schedule('mi_main')->provesTaskAbsence(), 'dynamic message providers');
        $old = new \DateTimeImmutable('-40 days');
        foreach ([['mi_mh', 'removed', $old], ['mi_mh', 'removed-recent', new \DateTimeImmutable('-10 days')], ['mi_mh', 'mh', $old], ['mi_main', 'gone', $old], ['mi_unregistered', 'x', $old]] as [$schedule, $task, $at]) {
            $this->record($at, label: $schedule.'/'.$task, run: Uuid::v7(), schedule: $schedule, task: $task, triggeredAt: $at);
        }

        $kept = $this->pruner()->prune(new PruneRequest(orphans: true), $this->context());
        self::assertSame([['schedule' => 'mi_mh', 'task' => 'removed']], $kept->orphanTasks);
        self::assertSame(0, $kept->executionsTotal(), 'the newest runs of an orphaned task stay protected');

        $result = $this->pruner()->prune(new PruneRequest(orphans: true, ignoreKeepPerTask: true), $this->context());
        self::assertSame(1, $result->executionsTotal());
        self::assertSame(['mi_main/gone', 'mi_mh/mh', 'mi_mh/removed-recent', 'mi_unregistered/x'], $this->labels(), 'provider uncertainty, minimum age, a present task and an unregistered schedule are no proof');
    }

    public function testTheDryRunCountsWithoutChangingAnythingAndWithoutTheLock(): void
    {
        $this->boot();
        for ($i = 0; $i < 7; ++$i) {
            $this->record(new \DateTimeImmutable('-20 days'), label: 'old'.$i);
        }
        $this->audit('old', '-400 days');
        $locks = $this->service('mi_test.locks');
        \assert($locks instanceof InsightLocks);
        $held = $locks->acquire(JournalPruner::LOCK_RESOURCE, 0.0); // a real run is running
        self::assertNotNull($held);

        $dry = $this->pruner()->prune(new PruneRequest(batchSize: 3, dryRun: true), $this->context());
        self::assertSame([ActionStatus::Success, 'dry_run', true, ['handled' => 7], 1, null, null], [$dry->status, $dry->reason, $dry->dryRun, $dry->executions, $dry->audit, $dry->actionId, $dry->auditStatus]);
        self::assertSame(4, $dry->batches, 'three execution batches and one audit batch');
        self::assertSame(7, \count($this->labels()), 'nothing deleted');
        self::assertSame(['old'], $this->auditActions(), 'no audit entry');

        $refused = $this->pruner()->prune(new PruneRequest(), $this->context());
        self::assertSame([ActionStatus::Failed, 'prune_running', null], [$refused->status, $refused->reason, $refused->auditStatus]);
        $locks->release($held);
        $real = $this->pruner()->prune(new PruneRequest(batchSize: 3), $this->context());
        self::assertSame([$dry->executions, $dry->audit, 4], [$real->executions, $real->audit, $real->batches], 'the dry run counted what the real run deletes');
    }

    public function testNothingIsDeletedWithoutADurableInitialAuditEntry(): void
    {
        $this->boot();
        $this->record(new \DateTimeImmutable('-20 days'), label: 'old');
        $journal = $this->journalConnection();
        $journal->beginTransaction();
        $open = $this->pruner()->prune(new PruneRequest(), $this->context());
        $journal->rollBack();
        self::assertSame([ActionStatus::Failed, 'transaction_open', null], [$open->status, $open->reason, $open->auditStatus]);

        $journal->executeStatement('DROP TABLE messenger_audit');
        $result = $this->pruner()->prune(new PruneRequest(), $this->context());
        self::assertSame([ActionStatus::Failed, 'audit_unavailable', null, 0], [$result->status, $result->reason, $result->auditStatus, $result->executionsTotal()]);
        self::assertSame(['old'], $this->labels());
    }

    public function testInvalidOptionsAreRejectedBeforeAnythingIsRead(): void
    {
        $this->boot(['scheduler' => ['enabled' => false]]);
        $this->record(new \DateTimeImmutable('-20 days'), label: 'old');
        foreach ([[new PruneRequest(batchSize: 20001), 'batch-size', 'above_maximum'], [new PruneRequest(orphans: true), 'orphans', 'scheduler_unavailable']] as [$request, $option, $reason]) {
            try {
                $this->pruner()->prune($request, $this->context());
                self::fail('accepted');
            } catch (InvalidPruneRequest $e) {
                self::assertSame([$option, $reason], [$e->option, $e->reason]);
            }
        }
        self::assertSame(['old'], $this->labels());
        self::assertSame([], $this->auditActions());
    }

    public function testALostLockEndsTheRunWithoutAFurtherDelete(): void
    {
        $this->boot(['locking' => ['store' => 'mi_test', 'lease' => 10.0], 'journal' => ['timeouts' => ['connect' => 1, 'read' => 2]]], ['controllable_lock' => true]);
        for ($i = 0; $i < 6; ++$i) {
            $this->record(new \DateTimeImmutable('-20 days'), label: 'old'.$i);
        }
        ControllableLockStore::$loseAfterRefreshes = 3; // acquisition, start and first batch confirmed, then the lock is lost

        $result = $this->pruner()->prune(new PruneRequest(batchSize: 2), $this->context());

        self::assertSame([ActionStatus::Partial, 'lock_lost', false, ['handled' => 2], 'partial'], [$result->status, $result->reason, $result->complete, $result->executions, $result->auditStatus]);
        self::assertCount(4, $this->labels(), 'no DELETE after the lost lock');
    }

    public function testALostLockWithinABatchReportsTheConfirmedStatementsOfIt(): void
    {
        $this->boot(['locking' => ['store' => 'mi_test', 'lease' => 10.0], 'journal' => ['timeouts' => ['connect' => 1, 'read' => 2]]], ['controllable_lock' => true]);
        $this->oldRows(JournalPruner::MAX_IDS_PER_DELETE + 1);
        ControllableLockStore::$loseAfterRefreshes = 3; // acquisition, start and the first statement confirmed, then lost

        $result = $this->pruner()->prune(new PruneRequest(batchSize: 5000), $this->context());

        self::assertSame([ActionStatus::Partial, 'lock_lost', ['handled' => JournalPruner::MAX_IDS_PER_DELETE], 1, 'partial'], [$result->status, $result->reason, $result->executions, $result->batches, $result->auditStatus], 'the confirmed first statement of the batch is reported');
        self::assertCount(1, $this->labels(), 'no second statement after the lost lock');
    }

    public function testAnUnknownOutcomeWithinABatchReportsTheConfirmedStatementsOfIt(): void
    {
        $this->boot([], self::faultJournal());
        $this->oldRows(JournalPruner::MAX_IDS_PER_DELETE + 1);
        AuditFaultConnection::$lostAfterExecutionDelete = true;
        AuditFaultConnection::$confirmedExecutionDeletes = 1;

        $result = $this->pruner()->prune(new PruneRequest(batchSize: 5000), $this->context());

        AuditFaultConnection::reset();
        self::assertSame([ActionStatus::Unknown, 'delete_unconfirmed', ['handled' => JournalPruner::MAX_IDS_PER_DELETE], 1, 'unknown'], [$result->status, $result->reason, $result->executions, $result->batches, $result->auditStatus], 'only the confirmed first statement is counted');
        self::assertCount(0, $this->labels(), 'the second statement went through unconfirmed and is not repeated');
    }

    public function testTheSoftTimeBudgetCompletesTheRunningBatchAndEndsSuccessfully(): void
    {
        $this->boot(['locking' => ['store' => 'mi_test', 'lease' => 10.0], 'journal' => ['timeouts' => ['connect' => 1, 'read' => 2]]], ['controllable_lock' => true]);
        for ($i = 0; $i < 6; ++$i) {
            $this->record(new \DateTimeImmutable('-20 days'), label: 'old'.$i);
        }
        // a slow lock store: acquisition and start take 1.6 s, every further statement 0.8 s; with a budget of 2 s the
        // first batch begins with 0.4 s to spare for the database work before it, the second check comes 0.4 s too late
        ControllableLockStore::$refreshDelayMicroseconds = 800_000;

        $result = $this->pruner()->prune(new PruneRequest(batchSize: 2, maxRuntime: 2), $this->context());

        self::assertSame([ActionStatus::Success, 'time_budget', false, 'success'], [$result->status, $result->reason, $result->complete, $result->auditStatus]);
        self::assertSame(['handled' => 2], $result->executions, 'the running batch is completed, then nothing more');
        self::assertCount(4, $this->labels());
        ControllableLockStore::$refreshDelayMicroseconds = 0;
        $next = $this->pruner()->prune(new PruneRequest(batchSize: 2), $this->context());
        self::assertSame([true, ['handled' => 4]], [$next->complete, $next->executions], 'the next run continues with the remaining data');
    }

    public function testADeleteWithAnUnknownOutcomeEndsTheRunAndIsNeverRepeated(): void
    {
        $this->boot([], self::faultJournal());
        for ($i = 0; $i < 6; ++$i) {
            $this->record(new \DateTimeImmutable('-20 days'), label: 'old'.$i);
        }
        // ConnectionLost, and the MySQL client error 2013 that DBAL reports as a plain driver error
        foreach ([[false, 4], [true, 2]] as [$clientError, $remaining]) {
            AuditFaultConnection::$lostAfterExecutionDelete = true;
            AuditFaultConnection::$lostAsClientError = $clientError;

            $result = $this->pruner()->prune(new PruneRequest(batchSize: 2), $this->context());

            AuditFaultConnection::reset();
            self::assertSame([ActionStatus::Unknown, 'delete_unconfirmed', false, [], 'unknown'], [$result->status, $result->reason, $result->complete, $result->executions, $result->auditStatus], 'only confirmed deletions are counted');
            self::assertCount($remaining, $this->labels(), 'the batch went through, no further DELETE');
        }
    }

    public function testWithoutADeterminableProtectionNothingIsDeleted(): void
    {
        $this->boot([], self::faultJournal());
        $this->record(new \DateTimeImmutable('-20 days'), label: 'old');
        AuditFaultConnection::$failQueryPattern = '/SELECT DISTINCT schedule_name/';

        $result = $this->pruner()->prune(new PruneRequest(), $this->context());

        AuditFaultConnection::reset();
        self::assertSame([ActionStatus::Failed, 'protection_unavailable', 'failed'], [$result->status, $result->reason, $result->auditStatus]);
        self::assertSame(['old'], $this->labels());

        AuditFaultConnection::$failQueryPattern = '/SELECT DISTINCT schedule_name/';
        $orphans = $this->pruner()->prune(new PruneRequest(orphans: true, ignoreKeepPerTask: true), $this->context());
        AuditFaultConnection::reset();
        self::assertSame([ActionStatus::Failed, 'orphans_unavailable'], [$orphans->status, $orphans->reason], 'the reason names the failed phase');
    }

    public function testExecutionsAreDeletedByTheirSelectedIdsAndAuditEntriesWithTheirRules(): void
    {
        $this->boot([], ['journal_url' => self::faultJournal()['journal_url'], 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['wrapper_class' => RecordingConnection::class]]]]]]);
        $this->oldRows(JournalPruner::MAX_IDS_PER_DELETE + 1);
        $this->record(new \DateTimeImmutable('-1 day'), label: 'young');
        $this->audit('old', '-400 days');
        RecordingConnection::reset();

        $result = $this->pruner()->prune(new PruneRequest(batchSize: 5000), $this->context());

        self::assertSame([ActionStatus::Success, ['handled' => JournalPruner::MAX_IDS_PER_DELETE + 1], 1, 2], [$result->status, $result->executions, $result->audit, $result->batches], 'one execution batch and one audit batch');
        self::assertSame(['young'], $this->labels());
        $deletes = array_values(array_filter(RecordingConnection::$statements, static fn (array $s): bool => str_starts_with($s['sql'], 'DELETE')));
        $ids = static function (array $statement): int {
            $params = $statement['params'] ?? null;

            return \is_array($params) && \is_array($params[0] ?? null) ? \count($params[0]) : -1;
        };
        // a long id list makes MySQL scan and lock the whole table: one batch in statements of at most 1000 ids
        self::assertSame([
            ['DELETE FROM messenger_execution WHERE id IN (?)', JournalPruner::MAX_IDS_PER_DELETE],
            ['DELETE FROM messenger_execution WHERE id IN (?)', 1],
            ['DELETE FROM messenger_audit WHERE id IN (?) AND created_at < ? AND action_id <> ?', 1],
        ], array_map(static fn (array $s): array => [$s['sql'], $ids($s)], $deletes), 'executions by their ids only; audit entries are updated, their rules stay in the statement');
    }

    public function testTheAuditEntryOfTheRunningPruneIsNeverDeleted(): void
    {
        $this->boot();
        $this->audit('old', '-400 days');
        // a clock two hours ahead of the audit writer: the entry of this run is older than the audit cutoff
        $pruner = new JournalPruner(
            $this->journal(),
            $this->writer(),
            $this->locks(),
            ['handled' => 3600, 'retrying' => 3600, 'failed' => 3600, 'skipped' => 3600],
            3600,
            10,
            86400,
            5000,
            20000,
            120,
            clock: static fn (): \DateTimeImmutable => new \DateTimeImmutable('+2 hours', new \DateTimeZone('UTC')),
        );

        $result = $pruner->prune(new PruneRequest(scope: PruneScope::Audit), $this->context());

        self::assertSame([ActionStatus::Success, 1, 'success'], [$result->status, $result->audit, $result->auditStatus]);
        self::assertSame(['journal_prune'], $this->auditActions());
    }

    /**
     * @param array<string, mixed> $insight
     * @param array<string, mixed> $options
     */
    private function boot(array $insight = [], array $options = []): void
    {
        ActionEventProbe::reset();
        $this->bootApp(['insight' => $insight + ['workers' => ['enabled' => false]]] + $options);
    }

    /**
     * Many old rows in a few multi-row statements: the fail-open recorder may drop a single row on a latency peak of a
     * durable server, which would break the setup of a test, not the rule under test.
     */
    private function oldRows(int $count): void
    {
        $finished = new \DateTimeImmutable('-20 days', new \DateTimeZone('UTC'));
        $rows = [];
        for ($i = 0; $i < $count; ++$i) {
            $rows[] = ExecutionRows::row(['finished_at' => $finished, 'label' => 'old']);
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            ExecutionRows::insert($this->journal(), $chunk);
        }
        self::assertSame($count, \count($this->labels()), 'test rows written');
    }

    private function pruner(): JournalPruner
    {
        $pruner = $this->service('mi_test.journal_pruner');
        \assert($pruner instanceof JournalPruner);

        return $pruner;
    }

    private function context(): ActionContext
    {
        return new ActionContext('cli:test', ActionSource::Cli);
    }

    private function journal(): Connection
    {
        return $this->journalConnection();
    }

    private function writer(): AuditWriter
    {
        $writer = $this->service('mi_test.audit_writer');
        \assert($writer instanceof AuditWriter);

        return $writer;
    }

    private function locks(): InsightLocks
    {
        $locks = $this->service('mi_test.locks');
        \assert($locks instanceof InsightLocks);

        return $locks;
    }

    private function audit(string $action, string $age): void
    {
        $id = $this->writer()->begin($action, $this->context(), 'test', null, null, []);
        $this->writer()->complete($id, 'success', []);
        $this->journal()->executeStatement('UPDATE messenger_audit SET created_at = ? WHERE action_id = ?', [new \DateTimeImmutable($age), Uuid::fromString($id)], ['vivace_insight_datetime_ms', 'uuid']);
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        $labels = array_map(static fn (mixed $l): string => \is_string($l) ? $l : '', $this->journal()->fetchFirstColumn('SELECT label FROM messenger_execution'));
        sort($labels);

        return $labels;
    }

    /**
     * @return list<string>
     */
    private function auditActions(): array
    {
        $actions = array_map(static fn (mixed $a): string => \is_string($a) ? $a : '', $this->journal()->fetchFirstColumn('SELECT action FROM messenger_audit'));
        sort($actions);

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    private function auditDetails(string $actionId): array
    {
        $details = $this->journal()->fetchOne('SELECT details FROM messenger_audit WHERE action_id = ?', [Uuid::fromString($actionId)], ['uuid']);
        /** @var array<string, mixed>|null $decoded */
        $decoded = \is_string($details) ? json_decode($details, true) : null;
        \assert(\is_array($decoded));

        return $decoded;
    }
}
