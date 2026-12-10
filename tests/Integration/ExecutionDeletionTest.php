<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\ExecutionDeletion;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;

/**
 * Audit-first deletion of journal executions: no deletion without a durable initial audit entry, the mutation result
 * and the audit status separately, a failing database ends a batch with the rest "not processed", bounded batches.
 *
 * Proves [test-plan/TM-69, TM-70]
 */
final class ExecutionDeletionTest extends InsightTestCase
{
    use JournalRows;

    protected function tearDown(): void
    {
        AuditFaultConnection::reset();
        parent::tearDown();
    }

    public function testSingleDeletionWritesTheAuditBeforeTheMutation(): void
    {
        $this->bootApp(self::faultJournal());
        $trace = Uuid::v7();
        $id = $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed, trace: $trace);
        $result = $this->deletion()->delete($id, $this->actor());
        self::assertSame([ActionStatus::Success, 'deleted', 'success'], [$result->status, $result->reason, $result->auditStatus]);
        self::assertSame(0, $this->executionCount($id));
        $audit = $this->audits();
        self::assertCount(1, $audit);
        self::assertSame(['execution_delete', 'backend', 'execution', $id, 'success'], [$audit[0]['action'], $audit[0]['source'], $audit[0]['target_type'], $audit[0]['target_identifier'], $audit[0]['status']]);
        self::assertSame($trace->toRfc4122(), Uuid::fromBinary(self::bin($audit[0]['trace_id']))->toRfc4122(), 'the trace of the deleted execution stays traceable');

        $missing = $this->deletion()->delete(Uuid::v7()->toRfc4122(), $this->actor());
        self::assertSame([ActionStatus::NotFound, null], [$missing->status, $missing->auditStatus], 'nothing to do: no audit entry');
        self::assertSame([ActionStatus::Failed, 'invalid_id'], [$this->deletion()->delete('no-uuid', $this->actor())->status, $this->deletion()->delete('no-uuid', $this->actor())->reason]);
        self::assertCount(1, $this->audits());
    }

    public function testNoDeletionWithoutTheInitialAuditEntry(): void
    {
        $this->bootApp(self::faultJournal());
        $id = $this->record(new \DateTimeImmutable('-1 minute'));
        AuditFaultConnection::$failInsert = true;
        $result = $this->deletion()->delete($id, $this->actor());
        self::assertSame([ActionStatus::Failed, 'audit_unavailable', null], [$result->status, $result->reason, $result->actionId]);
        self::assertSame(1, $this->executionCount($id), 'audit-first: nothing deleted');
        $batch = $this->deletion()->deleteBatch([$id], $this->actor());
        self::assertSame([ActionStatus::Failed, 'audit_unavailable', []], [$batch->status, $batch->reason, $batch->items]);
        self::assertSame(1, $this->executionCount($id));
    }

    public function testMutationAndAuditStatusAreReportedSeparately(): void
    {
        $this->bootApp(self::faultJournal());
        $first = $this->record(new \DateTimeImmutable('-2 minutes'));
        AuditFaultConnection::$failExecutionDelete = true;
        $failed = $this->deletion()->delete($first, $this->actor());
        self::assertSame([ActionStatus::Failed, 'delete_failed', 'failed'], [$failed->status, $failed->reason, $failed->auditStatus]);
        self::assertSame(1, $this->executionCount($first));
        AuditFaultConnection::$failExecutionDelete = false;
        AuditFaultConnection::$failUpdate = true;
        $pending = $this->deletion()->delete($first, $this->actor());
        self::assertSame([ActionStatus::Success, 'pending'], [$pending->status, $pending->auditStatus], 'deleted, the audit completion failed: pending stays recognizable');
        self::assertFalse($pending->auditCompleted());
        self::assertSame(0, $this->executionCount($first));
    }

    public function testAConnectionLostDuringTheDeleteIsAnUnknownOutcome(): void
    {
        $this->bootApp(self::faultJournal());
        // ConnectionLost, and the MySQL client error 2013 that DBAL reports as a plain driver error
        foreach ([false, true] as $clientError) {
            $id = $this->record(new \DateTimeImmutable('-2 minutes'));
            AuditFaultConnection::$lostAfterExecutionDelete = true;
            AuditFaultConnection::$lostAsClientError = $clientError;
            $result = $this->deletion()->delete($id, $this->actor());
            AuditFaultConnection::reset();

            self::assertSame([ActionStatus::Unknown, 'delete_unconfirmed', 'unknown'], [$result->status, $result->reason, $result->auditStatus], 'the statement may have been committed: unknown, never failed');
            self::assertSame(0, $this->executionCount($id), 'the statement was executed before the connection broke');
        }
    }

    public function testBatchesAreBoundedDeduplicatedAndStopOnADatabaseFailure(): void
    {
        $this->bootApp(self::faultJournal());
        $a = $this->record(new \DateTimeImmutable('-3 minutes'));
        $b = $this->record(new \DateTimeImmutable('-2 minutes'));
        $c = $this->record(new \DateTimeImmutable('-1 minute'));
        $absent = Uuid::v7()->toRfc4122();
        $refused = $this->deletion()->deleteBatch([$a, 'x'], $this->actor());
        self::assertSame([ActionStatus::Failed, 'invalid_id', null], [$refused->status, $refused->reason, $refused->actionId], 'validated before the audit: no audit entry');
        self::assertSame(1, $this->executionCount($a));
        $result = $this->deletion()->deleteBatch([$a, strtoupper($a), $absent], $this->actor());
        self::assertSame(ActionStatus::Success, $result->status, 'deleted or already gone');
        self::assertSame([$a], $result->deduplicated, 'canonical ids: the same execution in another letter case is a duplicate');
        self::assertSame(['success' => 1, 'not_found' => 1], $result->counts);
        self::assertSame('success', $result->auditStatus);
        self::assertSame(0, $this->executionCount($a));
        $gone = $this->deletion()->deleteBatch([$a, $absent], $this->actor());
        self::assertSame([ActionStatus::NotFound, 'not_found', 'failed'], [$gone->status, $gone->reason, $gone->auditStatus], 'nothing deleted: no success (audit: failed with the single results)');

        AuditFaultConnection::$failExecutionDelete = true;
        $stopped = $this->deletion()->deleteBatch([$b, $c], $this->actor());
        self::assertSame(['delete_failed', 'delete_failed', ActionStatus::Failed], [$stopped->reason, $stopped->aborted, $stopped->status]);
        self::assertSame([ActionStatus::Failed, ActionStatus::NotProcessed], [$stopped->items[0]->result->status, $stopped->items[1]->result->status], 'nothing is repeated after a failure');
        self::assertSame(1, $this->executionCount($c));

        $tooMany = $this->deletion()->deleteBatch(array_map(static fn (): string => Uuid::v7()->toRfc4122(), range(0, ExecutionDeletion::BATCH_LIMIT)), $this->actor());
        self::assertSame([ActionStatus::Failed, 'batch_limit_exceeded', null], [$tooMany->status, $tooMany->reason, $tooMany->actionId], 'refused before the audit');
        self::assertSame([ActionStatus::Failed, 'empty_batch'], [$this->deletion()->deleteBatch([], $this->actor())->status, $this->deletion()->deleteBatch([], $this->actor())->reason]);
        $actions = array_column($this->audits(), 'action');
        self::assertSame(['batch_execution_delete', 'batch_execution_delete', 'batch_execution_delete'], $actions, 'one summarized audit entry per executed batch, none for refused ones');
    }

    private function deletion(): ExecutionDeletion
    {
        $service = $this->service('mi_test.execution_deletion');
        \assert($service instanceof ExecutionDeletion);

        return $service;
    }

    private function actor(): ActionContext
    {
        return new ActionContext('tester', ActionSource::Backend);
    }

    private function executionCount(string $id): int
    {
        $count = $this->journalConnection()->fetchOne('SELECT COUNT(*) FROM messenger_execution WHERE execution_id = ?', [Uuid::fromString($id)], ['uuid']);

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function audits(): array
    {
        return array_values($this->journalConnection()->fetchAllAssociative('SELECT * FROM messenger_audit ORDER BY id'));
    }

    private static function bin(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }
}
