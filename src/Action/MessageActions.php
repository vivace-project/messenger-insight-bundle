<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\AuditNotDurable;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\MessageRemovedEvent;
use Vivace\MessengerInsightBundle\Event\MessageRetriedEvent;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockUnavailable;
use Vivace\MessengerInsightBundle\Scheduling\RunIds;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;
use Vivace\MessengerInsightBundle\Stamp\ManualRetryStamp;
use Vivace\MessengerInsightBundle\Stamp\StampValues;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tracking\TrackingMiddleware;
use Vivace\MessengerInsightBundle\Transport\Capability;
use Vivace\MessengerInsightBundle\Transport\MessageIds;
use Vivace\MessengerInsightBundle\Transport\NativeTransportIntrospection;
use Vivace\MessengerInsightBundle\Transport\TransportInfo;
use Vivace\MessengerInsightBundle\Transport\TransportRegistry;

/**
 * Administrative retry and remove of transport messages - the only mutating path, shared by backend, CLI and direct
 * PHP calls. No unprotected variant exists.
 *
 * Order of a single action:
 *  1. transport, capability (incl. lock store, lease, sender guard) and canonical id;
 *  2. shared action lock on the canonical native id (budget 2 s, batch item 0.2 s);
 *  3. under the lock: no open transaction on the source connection, load through the selected receiver, stored id
 *     equals the requested id, only this loaded envelope is mutated; for a retry the prepared envelope, the actual
 *     routing pre-check and no open transaction on target connections;
 *  4. lock confirmed, durable independent "pending" audit entry (refusals before this step change nothing and create
 *     no entry);
 *  5. lock confirmed again; mutation: retry = native redispatch split into send and ack - the sender guard validates the
 *     complete selected sender list before the first send; the original is acknowledged only after a confirmed send to
 *     persistent senders, without open target transaction and with a still valid lock; remove = native reject, the
 *     success confirmed by a renewed read;
 *  6. audit completion (a failure leaves "pending", the mutation is never repeated), events, lock release.
 *
 * Lost lock before the mutation: failed/lock_lost; during or after the send: no ack, unknown + duplicate_possible.
 * Ambiguous outcomes are never repeated automatically. Locks exclude concurrent Insight actions only; native CLI
 * commands, workers and external tools do not take part: no exactly-once guarantee.
 */
final class MessageActions
{
    public const float LOCK_BUDGET = 2.0;
    public const float BATCH_ITEM_LOCK_BUDGET = 0.2;
    private const array SYSTEMIC = ['transport_unavailable', 'lock_unavailable', 'lock_lost', 'source_transaction_open', 'target_transaction_open', 'transaction_state_unknown', 'lease_not_safe'];

    private readonly GuardedDispatch $guarded;
    private readonly IsolatedEvents $events;

    /**
     * @param array<string, bool>  $guardedBuses      bus service id => sender guard and action guard middleware integrated
     * @param array<string, float> $operationTimeouts transport => declared operation budget in seconds
     *                                                [tech-decisions/TD-117]
     */
    public function __construct(
        private readonly TransportRegistry $registry,
        private readonly InsightLocks $locks,
        private readonly AuditWriter $audit,
        private readonly MessageBusInterface $bus,
        private readonly SendersLocatorInterface $senders,
        private readonly SenderGuard $guard,
        private readonly SenderClassifier $classifier,
        private readonly array $guardedBuses,
        private readonly ?string $defaultBus,
        private readonly ?FailedMessageRepository $failures = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly array $operationTimeouts = [],
        private readonly float $journalStepBudget = 7.0,
        private readonly int $retryBatchLimit = 50,
        private readonly int $removeBatchLimit = 100,
        private readonly float $batchTimeBudget = 15.0,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?RunIds $runIds = null,
    ) {
        $this->guarded = new GuardedDispatch($bus, $guard);
        $this->events = new IsolatedEvents($dispatcher, $logger);
    }

    public function retry(string $transport, string $id, ActionContext $context): ActionResult
    {
        return $this->single('retry', $transport, $id, $context);
    }

    public function remove(string $transport, string $id, ActionContext $context): ActionResult
    {
        return $this->single('remove', $transport, $id, $context);
    }

    /**
     * @param list<string> $ids explicitly selected canonical native ids of currently loaded messages of one transport
     */
    public function retryBatch(string $transport, array $ids, ActionContext $context): BatchResult
    {
        return $this->batch('retry', $transport, $ids, $context);
    }

    /**
     * @param list<string> $ids explicitly selected canonical native ids of currently loaded messages of one transport
     */
    public function removeBatch(string $transport, array $ids, ActionContext $context): BatchResult
    {
        return $this->batch('remove', $transport, $ids, $context);
    }

    /**
     * Effective capability of an operation on a transport: transport-intrinsic capability, lock store, lease and
     * declared operation budgets (source part), sender guard integration on the default bus. Insight disables what it
     * cannot secure; a role can never re-enable it.
     *
     * @param 'retry'|'remove' $operation
     */
    public function capability(string $operation, string $transport): Capability
    {
        $info = $this->registry->get($transport);
        if (null === $info) {
            return Capability::unavailable('unknown_transport');
        }
        $capability = 'retry' === $operation ? $info->retry : $info->remove;
        $capability = $capability->and($this->lease($info, []));
        if ('retry' === $operation && $capability->isSupported() && !($this->guardedBuses[$this->defaultBus ?? ''] ?? false)) {
            return Capability::disabled('sender_guard_unavailable');
        }

        return $capability;
    }

    /**
     * @param 'retry'|'remove' $operation
     */
    private function single(string $operation, string $transport, string $id, ActionContext $context): ActionResult
    {
        $info = $this->registry->get($transport);
        $refusal = $this->validate($operation, $info, $id);
        if (null !== $refusal) {
            return $refusal;
        }
        \assert(null !== $info);
        $result = $this->locked($operation, $info, $id, $context, null, self::LOCK_BUDGET);
        if (null !== $result->actionId) {
            $this->completed($operation, $info->name, $id, $result, [], $context);
        }

        return $result;
    }

    /**
     * @param 'retry'|'remove' $operation
     */
    private function validate(string $operation, ?TransportInfo $info, string $id): ?ActionResult
    {
        if (null === $info) {
            return new ActionResult(ActionStatus::Failed, 'unknown_transport');
        }
        $capability = $this->capability($operation, $info->name);
        if (!$capability->isSupported()) {
            return new ActionResult(ActionStatus::Failed, $capability->reason ?? 'not_supported', details: ['capability' => $capability->state]);
        }
        if (!MessageIds::isCanonical($info->idFormat, $id)) {
            return new ActionResult(ActionStatus::Failed, 'non_canonical_id');
        }

        return null;
    }

    /**
     * One operation under the shared action lock. $batchActionId: the batch's audit entry (one per batch);
     * otherwise this operation creates its own entry after all checks.
     *
     * @param 'retry'|'remove' $operation
     */
    private function locked(string $operation, TransportInfo $info, string $id, ActionContext $context, ?string $batchActionId, float $lockBudget): ActionResult
    {
        try {
            $lock = $this->locks->acquire('action.'.$id, $lockBudget);
        } catch (LockUnavailable) {
            return new ActionResult(ActionStatus::Failed, 'lock_unavailable'); // no unprotected action [tech-decisions/TD-052]
        }
        if (null === $lock) {
            return new ActionResult(ActionStatus::Failed, 'lock_timeout');
        }
        try {
            $receiver = $this->registry->transport($info->name);
            if (!$receiver instanceof ReceiverInterface) {
                return new ActionResult(ActionStatus::Failed, 'transport_unavailable');
            }
            try {
                $envelope = $this->find($info, $receiver, $id); // re-read under the lock [tech-decisions/TD-052]
            } catch (\Throwable $e) {
                return new ActionResult(ActionStatus::Failed, 'transport_unavailable', details: ['error_class' => $e::class]);
            }
            // after the find: a lazily connected source with auto_commit=false has its implicit transaction only now
            if (false !== ($open = self::transactionOpen($receiver))) {
                return new ActionResult(ActionStatus::Failed, true === $open ? 'source_transaction_open' : 'transaction_state_unknown');
            }
            if (null === $envelope) {
                return new ActionResult(ActionStatus::NotFound, 'not_found');
            }
            if (MessageIds::stored($envelope) !== $id) {
                // positive membership [tech-decisions/TD-058]: only the envelope loaded through the selected receiver
                // with exactly the
                // requested id is ever passed to a native ack/reject
                return new ActionResult(ActionStatus::Failed, 'id_not_confirmed');
            }
            if (NativeTransportIntrospection::REDIS === $receiver::class && false !== ($pending = NativeTransportIntrospection::redisPending($receiver, $id))) {
                // an entry delivered to a consumer and not yet acknowledged is in processing; removing it would
                // make that worker's own ack fail (native TransportException, worker stops): refused, nothing changed
                return new ActionResult(ActionStatus::Failed, true === $pending ? 'in_delivery' : 'delivery_state_unknown');
            }
            $trace = TraceStamp::lastValid($envelope)?->traceId;
            $plan = 'retry' === $operation ? $this->planRetry($info, $envelope) : ['refusal' => $this->lease($info, [])->isSupported() ? null : new ActionResult(ActionStatus::Failed, 'lease_not_safe'), 'prepared' => null, 'details' => []];
            if (null !== $plan['refusal']) {
                return $plan['refusal'];
            }
            if (!$this->locks->confirm($lock)) {
                return new ActionResult(ActionStatus::Failed, 'lock_lost'); // expiring lease ran out during the checks
            }
            $actionId = $batchActionId;
            if (null === $actionId) {
                try {
                    $actionId = $this->audit->begin($operation, $context, 'transport_message', $info->name.'#'.$id, $trace, ['operation' => $operation, 'transport' => $info->name, 'message_id' => $id] + $plan['details']);
                } catch (AuditNotDurable) {
                    return new ActionResult(ActionStatus::Failed, 'audit_not_durable'); // audit-first: nothing happened
                } catch (\Throwable $e) {
                    return new ActionResult(ActionStatus::Failed, 'audit_unavailable', details: ['error_class' => $e::class]);
                }
            }
            $result = match (true) {
                !$this->locks->confirm($lock) => new ActionResult(ActionStatus::Failed, 'lock_lost'),
                'retry' === $operation => $this->redispatch($info, $receiver, $envelope, $plan['prepared'] ?? $envelope, $actionId, $lock),
                default => $this->reject($info, $receiver, $envelope, $id),
            };
            $result = $result->withDetails($plan['details']);
            if (null !== $batchActionId) {
                return new ActionResult($result->status, $result->reason, $batchActionId, null, $result->duplicatePossible, $result->details + ['trace_id' => $trace]);
            }

            return $result->withAudit($actionId, $this->finishAudit($actionId, $result->status->auditStatus(), ['operation' => $operation, 'transport' => $info->name, 'message_id' => $id, 'status' => $result->status->value, 'reason' => $result->reason, 'duplicate_possible' => $result->duplicatePossible] + $result->details))->withDetails(['trace_id' => $trace]);
        } finally {
            $this->locks->release($lock);
        }
    }

    /**
     * Retry preparation under the lock: native redispatch preparation, historical DelayStamps
     * removed (no switch; delays added by the current routing during the dispatch still apply), the routing of the
     * prepared envelope pre-checked with the native senders locator, no open transaction on target connections, the
     * lease covering every step (expiring store).
     *
     * @return array{refusal: ?ActionResult, prepared: ?Envelope, details: array<string, mixed>}
     */
    private function planRetry(TransportInfo $info, Envelope $envelope): array
    {
        if (MessageIds::undecodable($envelope)) {
            return ['refusal' => new ActionResult(ActionStatus::Failed, 'undecodable'), 'prepared' => null, 'details' => []]; // no guessed class
        }
        $this->runIds?->acceptReceived($envelope); // a retried scheduled message keeps its run
        $prepared = FailedMessageRepository::prepareForRedispatch($envelope);
        $details = [];
        $delay = $prepared->last(DelayStamp::class)?->getDelay();
        if (null !== $delay) {
            $details['historical_delay_removed_ms'] = $delay;
        }
        $prepared = $prepared->withoutAll(DelayStamp::class)->withoutAll(ManualRetryStamp::class)->withoutAll(ActionDispatchStamp::class);
        $bus = $prepared->last(BusNameStamp::class)?->getBusName() ?? $this->defaultBus;
        if (null === $bus || !($this->guardedBuses[$bus] ?? false)) {
            return ['refusal' => new ActionResult(ActionStatus::Failed, 'sender_guard_unavailable', details: ['bus' => $bus]), 'prepared' => null, 'details' => $details];
        }
        try {
            $assessment = $this->classifier->assess($this->senders->getSenders($prepared), $prepared);
        } catch (\Throwable $e) {
            return ['refusal' => new ActionResult(ActionStatus::Failed, 'routing_error', details: ['error_class' => $e::class]), 'prepared' => null, 'details' => $details];
        }
        $details['routing'] = ['bus' => $bus, 'senders' => $assessment['senders']];
        if (!$assessment['allowed']) {
            return ['refusal' => new ActionResult(ActionStatus::Failed, $assessment['reason'], details: $details), 'prepared' => null, 'details' => $details];
        }
        foreach ($assessment['connections'] as $connection) {
            if ($connection->isTransactionActive()) {
                return ['refusal' => new ActionResult(ActionStatus::Failed, 'target_transaction_open', details: $details), 'prepared' => null, 'details' => $details];
            }
        }
        if (!$this->lease($info, array_column($assessment['senders'], 'alias'))->isSupported()) {
            return ['refusal' => new ActionResult(ActionStatus::Failed, 'lease_not_safe', details: $details), 'prepared' => null, 'details' => $details];
        }

        return ['refusal' => null, 'prepared' => $prepared, 'details' => $details];
    }

    private function redispatch(TransportInfo $info, ReceiverInterface $receiver, Envelope $original, Envelope $prepared, string $actionId, LockInterface $lock): ActionResult
    {
        $previous = TrackingMiddleware::lastValidAttempt($prepared);
        $next = StampValues::nextAttempt($previous);
        $sent = null === $next
            ? $this->guarded->dispatch($prepared)
            : $this->guarded->dispatch($prepared, new ManualRetryStamp($actionId, $next, $previous > 0 ? $previous : null));
        if (ActionStatus::Success !== $sent->status) {
            return $sent; // refused, nothing sent, or unconfirmed: the original stays (no loss)
        }
        $sentTo = $sent->details['senders'] ?? [];
        if (!$this->locks->confirm($lock)) {
            // the lease ran out during the (blocking) send: another action may hold the lock - no ack
            // [tech-decisions/TD-059]
            return new ActionResult(ActionStatus::Unknown, 'lock_lost_during_action', duplicatePossible: true, details: ['senders' => $sentTo]);
        }
        if (false !== ($open = self::transactionOpen($receiver))) {
            return new ActionResult(ActionStatus::Partial, 'redispatched_original_not_removed', duplicatePossible: true, details: ['senders' => $sentTo, 'cause' => true === $open ? 'source_transaction_open' : 'transaction_state_unknown']);
        }
        try {
            $receiver->ack($original); // native: ack, not reject (FailedMessageRepository::redispatch)
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Partial, 'redispatched_original_not_removed', duplicatePossible: true, details: ['senders' => $sentTo, 'error_class' => $e::class]);
        }

        return new ActionResult(ActionStatus::Success, 'redispatched', details: ['senders' => $sentTo]);
    }

    private function reject(TransportInfo $info, ReceiverInterface $receiver, Envelope $envelope, string $id): ActionResult
    {
        if (false !== ($open = self::transactionOpen($receiver))) {
            return new ActionResult(ActionStatus::Failed, true === $open ? 'source_transaction_open' : 'transaction_state_unknown');
        }
        $note = ['running_handler' => 'not_interrupted']; // removing the stored entry never stops a running handler
        try {
            $receiver->reject($envelope);
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Unknown, 'reject_unconfirmed', details: $note + ['error_class' => $e::class]);
        }
        try {
            // native reject() reports nothing (Doctrine deletes by id silently): confirm by re-reading
            return null === $this->find($info, $receiver, $id)
                ? new ActionResult(ActionStatus::Success, 'removed', details: $note)
                : new ActionResult(ActionStatus::Unknown, 'still_present_after_reject', details: $note);
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Unknown, 'removal_unconfirmed', details: $note + ['error_class' => $e::class]);
        }
    }

    /**
     * @param 'retry'|'remove' $operation
     * @param list<string>     $ids
     */
    private function batch(string $operation, string $transport, array $ids, ActionContext $context): BatchResult
    {
        $requested = \count($ids);
        $limit = 'retry' === $operation ? $this->retryBatchLimit : $this->removeBatchLimit;
        $info = $this->registry->get($transport);
        if ([] === $ids) {
            return self::refused($operation, $transport, $requested, 'empty_batch');
        }
        $unique = [];
        $deduplicated = [];
        $seen = [];
        foreach ($ids as $id) {
            if (!\is_string($id)) { // public API: defensive
                return self::refused($operation, $transport, $requested, 'invalid_ids');
            }
            $key = 's'.$id; // never a numeric array key: exact strings, "7" and "07" are different requests
            if (isset($seen[$key])) {
                $deduplicated[$key] = $id;
                continue;
            }
            $seen[$key] = true;
            $unique[] = $id;
            if (\count($unique) > $limit) {
                return self::refused($operation, $transport, $requested, 'batch_limit_exceeded');
            }
        }
        $deduplicated = array_values($deduplicated);
        if (\count($unique) > $limit) {
            return self::refused($operation, $transport, $requested, 'batch_limit_exceeded');
        }
        $invalid = array_values(array_filter($unique, static fn (string $id): bool => !MessageIds::isCanonical($info?->idFormat, $id)));
        if (null !== $info && [] !== $invalid) {
            $items = [];
            foreach ($invalid as $id) {
                $items[] = new BatchItem($id, new ActionResult(ActionStatus::NotProcessed, 'non_canonical_id'));
            }

            return self::refused($operation, $transport, $requested, 'invalid_ids', $items); // validated for the whole request before the first operation
        }
        $refusal = $this->validate($operation, $info, $unique[0]);
        if (null !== $refusal) {
            return self::refused($operation, $transport, $requested, $refusal->reason);
        }
        \assert(null !== $info);
        try {
            $actionId = $this->audit->begin('batch_'.$operation, $context, 'transport', $transport, null, ['operation' => $operation, 'transport' => $transport, 'requested' => $requested, 'unique' => \count($unique), 'deduplicated_count' => \count($deduplicated)]);
        } catch (AuditNotDurable) {
            return self::refused($operation, $transport, $requested, 'audit_not_durable');
        } catch (\Throwable) {
            return self::refused($operation, $transport, $requested, 'audit_unavailable');
        }
        $deadline = hrtime(true) + (int) round($this->batchTimeBudget * 1_000_000_000); // soft: a running operation is not interrupted
        $items = [];
        $aborted = null;
        foreach ($unique as $id) {
            if (null === $aborted && hrtime(true) >= $deadline) {
                $aborted = 'time_budget_exceeded';
            }
            if (null !== $aborted) {
                $items[] = new BatchItem($id, new ActionResult(ActionStatus::NotProcessed, $aborted));
                continue;
            }
            $result = $this->locked($operation, $info, $id, $context, $actionId, self::BATCH_ITEM_LOCK_BUDGET);
            $items[] = new BatchItem($id, $result);
            if ($result->status->ambiguous()) {
                $aborted = 'stopped_after_ambiguous_outcome'; // an ambiguous mutation points to a systemic problem
            } elseif (\in_array($result->reason, self::SYSTEMIC, true)) {
                $aborted = 'systemic_failure';
            }
        }
        $counts = [];
        $itemDetails = [];
        foreach ($items as $item) {
            $counts[$item->result->status->value] = ($counts[$item->result->status->value] ?? 0) + 1;
            $itemDetails[] = array_filter(['id' => $item->id, 'status' => $item->result->status->value, 'reason' => $item->result->reason, 'duplicate_possible' => $item->result->duplicatePossible ?: null]);
        }
        $succeeded = $counts[ActionStatus::Success->value] ?? 0;
        $status = match (true) {
            $succeeded === \count($unique) => ActionStatus::Success,
            0 === $succeeded && 0 === ($counts[ActionStatus::Partial->value] ?? 0) && 0 === ($counts[ActionStatus::Unknown->value] ?? 0) => ActionStatus::Failed,
            0 === $succeeded && 0 === ($counts[ActionStatus::Partial->value] ?? 0) => ActionStatus::Unknown,
            default => ActionStatus::Partial,
        };
        $duplicatePossible = array_any($items, static fn (BatchItem $item): bool => $item->result->duplicatePossible);
        $auditStatus = $this->finishAudit($actionId, $status->auditStatus(), ['operation' => $operation, 'transport' => $transport, 'requested' => $requested, 'deduplicated_count' => \count($deduplicated), 'counts' => $counts, 'aborted' => $aborted, 'duplicate_possible' => $duplicatePossible, 'items' => $itemDetails]);
        $result = new BatchResult($status, $aborted ?? 'completed', $operation, $transport, $actionId, $auditStatus, $requested, $deduplicated, $items, $counts, $aborted);
        foreach ($items as $item) {
            if (ActionStatus::Success === $item->result->status) {
                $this->itemEvent($operation, $transport, $item->id, $item->result, $actionId, $context);
            }
        }
        $this->dispatch(new AdministrativeActionCompletedEvent($actionId, 'batch_'.$operation, $transport, null, $status->value, $result->reason, $auditStatus, $duplicatePossible, $counts, $context->actorIdentifier, $context->source));

        return $result;
    }

    /**
     * @param list<BatchItem> $items
     */
    private static function refused(string $operation, string $transport, int $requested, string $reason, array $items = []): BatchResult
    {
        return new BatchResult(ActionStatus::Failed, $reason, $operation, $transport, null, null, $requested, [], $items, [], null);
    }

    /**
     * Lease safety [tech-decisions/TD-117]: a non-expiring store keeps the lock while the process lives; an expiring
     * store needs declared operation budgets for every involved transport, and each single step between two lock
     * confirmations (find, audit insert, send to all senders, ack) must stay below the lease. Otherwise the mutation is
     * disabled; a Doctor warning alone would not suffice.
     *
     * @param list<string> $targets aliases of the selected senders (retry)
     */
    private function lease(TransportInfo $source, array $targets): Capability
    {
        $store = $this->locks->storeInfo();
        if (!$store->usable()) {
            return Capability::disabled('lock_store_unavailable');
        }
        if (!$store->expiring()) {
            return Capability::supported();
        }
        $budget = $this->operationTimeouts[$source->name] ?? null;
        $send = 0.0;
        foreach ($targets as $target) {
            $declared = $this->operationTimeouts[$target] ?? null;
            if (null === $declared) {
                return Capability::disabled('lease_not_safe');
            }
            $send += $declared;
        }
        if (null === $budget || max($budget, $this->journalStepBudget, $send) >= $this->locks->lease()) {
            return Capability::disabled('lease_not_safe');
        }

        return Capability::supported();
    }

    private function find(TransportInfo $info, ReceiverInterface $receiver, string $id): ?Envelope
    {
        if ($info->isFailureTransport && null !== $this->failures) {
            return $this->failures->find($id, $info->name); // native: tolerates unknown classes while reading
        }

        return $receiver instanceof ListableReceiverInterface ? $receiver->find($id) : null;
    }

    /**
     * Open transaction on the connection of a native Doctrine transport (incl. nesting); null when the state of a
     * transport that has a connection cannot be determined, false for transports without transactions.
     */
    private static function transactionOpen(object $transport): ?bool
    {
        if (NativeTransportIntrospection::DOCTRINE !== $transport::class) {
            return false; // Redis streams: no transaction (the action capability exists only for verified receivers)
        }
        $doctrine = NativeTransportIntrospection::doctrine($transport);
        if (null === $doctrine) {
            return null;
        }
        try {
            return $doctrine['connection']->isTransactionActive();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $details
     */
    private function finishAudit(string $actionId, string $status, array $details): string
    {
        return $this->audit->complete($actionId, $status, $details, $this->logger);
    }

    /**
     * @param array<string, int> $counts
     */
    private function completed(string $operation, string $transport, string $id, ActionResult $result, array $counts, ActionContext $context): void
    {
        \assert(null !== $result->actionId && null !== $result->auditStatus);
        if (ActionStatus::Success === $result->status) {
            $this->itemEvent($operation, $transport, $id, $result, null, $context);
        }
        $this->dispatch(new AdministrativeActionCompletedEvent($result->actionId, $operation, $transport, $id, $result->status->value, $result->reason, $result->auditStatus, $result->duplicatePossible, $counts, $context->actorIdentifier, $context->source));
    }

    private function itemEvent(string $operation, string $transport, string $id, ActionResult $result, ?string $batchActionId, ActionContext $context): void
    {
        $trace = \is_string($result->details['trace_id'] ?? null) ? $result->details['trace_id'] : null;
        $actionId = $result->actionId ?? $batchActionId ?? '';
        $senders = \is_array($result->details['senders'] ?? null) ? array_values(array_filter($result->details['senders'], 'is_string')) : [];
        $this->dispatch('retry' === $operation
            ? new MessageRetriedEvent($actionId, $transport, $id, $trace, $senders, $context->actorIdentifier, $context->source, $batchActionId)
            : new MessageRemovedEvent($actionId, $transport, $id, $trace, $context->actorIdentifier, $context->source, $batchActionId));
    }

    /**
     * Listener isolation: every listener runs in its own try/catch; a failing listener neither repeats the
     * mutation nor changes the result or the audit, and the other listeners still run.
     */
    private function dispatch(object $event): void
    {
        $this->events->dispatch($event);
    }
}
