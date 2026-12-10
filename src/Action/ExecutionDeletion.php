<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\AuditNotDurable;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Journal\ConnectionErrors;

/**
 * Deletes single executions or a bounded batch from the journal, audit-first [tech-decisions/TD-053]: nothing is
 * deleted without a durable initial audit entry; the mutation result and the audit status are reported separately;
 * a failure ends a batch with the remaining items "not processed". No automatic retention (that is the prune command).
 *
 * The caller authorizes (backend: role and CSRF); the actor comes from a trusted ActionContext.
 */
final class ExecutionDeletion
{
    public const int BATCH_LIMIT = 100;
    private const string TABLE = 'messenger_execution';

    private readonly IsolatedEvents $events;

    public function __construct(
        private readonly Connection $connection,
        private readonly AuditWriter $audit,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->events = new IsolatedEvents($dispatcher, $logger);
    }

    public function delete(string $executionId, ActionContext $context): ActionResult
    {
        if (!Uuid::isValid($executionId)) {
            return new ActionResult(ActionStatus::Failed, 'invalid_id');
        }
        $trace = $this->trace($executionId);
        if (false === $trace) {
            return new ActionResult(ActionStatus::NotFound, 'not_found'); // nothing to do, no audit entry
        }
        try {
            $actionId = $this->audit->begin('execution_delete', $context, 'execution', $executionId, $trace, []);
        } catch (AuditNotDurable) {
            return new ActionResult(ActionStatus::Failed, 'audit_not_durable');
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'audit_unavailable', details: ['error_class' => $e::class]);
        }
        $result = $this->deleteOne($executionId);
        $audit = $this->audit->complete($actionId, self::auditStatus($result->status), ['reason' => $result->reason], $this->logger);
        $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, 'execution_delete', '', $executionId, $result->status->value, $result->reason, $audit, false, [], $context->actorIdentifier, $context->source));

        return new ActionResult($result->status, $result->reason, $actionId, $audit, false, $result->details);
    }

    /**
     * @param list<string> $executionIds
     */
    public function deleteBatch(array $executionIds, ActionContext $context): BatchResult
    {
        // validated and canonical before the audit: a refused request leaves no audit entry
        $canonical = [];
        foreach ($executionIds as $id) {
            if (!Uuid::isValid($id)) {
                return new BatchResult(ActionStatus::Failed, 'invalid_id', 'execution_delete', '', null, null, \count($executionIds), [], [], [], null);
            }
            $canonical[] = Uuid::fromString($id)->toRfc4122();
        }
        $unique = array_values(array_unique($canonical));
        $deduplicated = array_values(array_diff_key($canonical, array_unique($canonical)));
        if ([] === $unique || \count($unique) > self::BATCH_LIMIT) {
            return new BatchResult(ActionStatus::Failed, [] === $unique ? 'empty_batch' : 'batch_limit_exceeded', 'execution_delete', '', null, null, \count($executionIds), $deduplicated, [], [], null);
        }
        try {
            $actionId = $this->audit->begin('batch_execution_delete', $context, 'execution', null, null, ['requested' => \count($unique)]);
        } catch (AuditNotDurable) {
            return new BatchResult(ActionStatus::Failed, 'audit_not_durable', 'execution_delete', '', null, null, \count($executionIds), $deduplicated, [], [], null);
        } catch (\Throwable) {
            return new BatchResult(ActionStatus::Failed, 'audit_unavailable', 'execution_delete', '', null, null, \count($executionIds), $deduplicated, [], [], null);
        }
        $items = [];
        $counts = [];
        $aborted = null;
        foreach ($unique as $id) {
            if (null !== $aborted) {
                $result = new ActionResult(ActionStatus::NotProcessed, 'not_processed');
            } else {
                $result = $this->deleteOne($id);
                if (ActionStatus::Failed === $result->status || ActionStatus::Unknown === $result->status) {
                    $aborted = $result->reason; // a failing database ends the batch, nothing is repeated
                }
            }
            $items[] = new BatchItem($id, $result);
            $counts[$result->status->value] = ($counts[$result->status->value] ?? 0) + 1;
        }
        $deleted = $counts[ActionStatus::Success->value] ?? 0;
        $troubled = isset($counts[ActionStatus::Failed->value]) || isset($counts[ActionStatus::Unknown->value]) || isset($counts[ActionStatus::NotProcessed->value]);
        $status = match (true) {
            !$troubled && $deleted > 0 => ActionStatus::Success,  // deleted or already gone
            !$troubled => ActionStatus::NotFound, // nothing was there to delete
            $deleted > 0 => ActionStatus::Partial,
            isset($counts[ActionStatus::Unknown->value]) => ActionStatus::Unknown,
            default => ActionStatus::Failed,
        };
        $reason = $aborted ?? (ActionStatus::NotFound === $status ? 'not_found' : 'deleted');
        $audit = $this->audit->complete($actionId, self::auditStatus($status), ['counts' => $counts, 'items' => array_map(static fn (BatchItem $i): array => ['id' => $i->id, 'status' => $i->result->status->value, 'reason' => $i->result->reason], $items)], $this->logger);
        $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, 'batch_execution_delete', '', null, $status->value, $reason, $audit, false, $counts, $context->actorIdentifier, $context->source));

        return new BatchResult($status, $reason, 'execution_delete', '', $actionId, $audit, \count($executionIds), $deduplicated, $items, $counts, $aborted);
    }

    /**
     * The final audit status (success, partial, failed, unknown): "nothing to delete" is recorded as failed with the
     * single results in the details, as for the transport actions.
     */
    private static function auditStatus(ActionStatus $status): string
    {
        return $status->auditStatus();
    }

    private function deleteOne(string $executionId): ActionResult
    {
        try {
            $deleted = $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE execution_id = ?', self::TABLE), [Uuid::fromString($executionId)], ['uuid']);
        } catch (\Throwable $e) {
            if (ConnectionErrors::lostDuringStatement($e)) {
                // the statement may have reached the server: the outcome is unknown; the audit completion reconnects
                ConnectionErrors::discard($this->connection);

                return new ActionResult(ActionStatus::Unknown, 'delete_unconfirmed', details: ['error_class' => $e::class]);
            }

            return new ActionResult(ActionStatus::Failed, 'delete_failed', details: ['error_class' => $e::class]);
        }

        return 1 <= (int) $deleted ? new ActionResult(ActionStatus::Success, 'deleted') : new ActionResult(ActionStatus::NotFound, 'not_found');
    }

    /**
     * The trace of the execution for the audit entry; false when the execution does not exist.
     */
    private function trace(string $executionId): string|false|null
    {
        try {
            $value = $this->connection->fetchOne(\sprintf('SELECT trace_id FROM %s WHERE execution_id = ?', self::TABLE), [Uuid::fromString($executionId)], ['uuid']);
        } catch (\Throwable) {
            return null; // unknown: the audit-first attempt decides
        }
        if (false === $value) {
            return false;
        }

        return \is_string($value) && 16 === \strlen($value) ? Uuid::fromBinary($value)->toRfc4122() : null;
    }
}
