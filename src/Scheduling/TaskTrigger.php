<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Action\ActionResult;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\GuardedDispatch;
use Vivace\MessengerInsightBundle\Action\IsolatedEvents;
use Vivace\MessengerInsightBundle\Action\SenderClassifier;
use Vivace\MessengerInsightBundle\Action\SenderGuard;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\AuditNotDurable;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\ScheduleTriggeredEvent;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockUnavailable;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Transport\Capability;

/**
 * Manual trigger of a scheduler task: the only path, shared by backend, CLI and direct PHP calls.
 *
 * Binding order [tech-decisions/TD-068]:
 *  1. capability and task check;
 *  2. shared action lock of the task;
 *  3. task resolved again under the lock;
 *  4. durable independent audit entry;
 *  5. new UUIDv7 run id;
 *  6. bounded message generation (up to max + 1);
 *  7. complete set and routing validated before the first send;
 *  8. asynchronous send with lock ownership confirmed before every send;
 *  9. audit completion and events.
 *
 * On a limit violation, a provider error or a refused route nothing is sent. A partial send happens only through send
 * failures after the start and is reported as partial or unknown; nothing ambiguous is repeated automatically.
 * No ScheduledStamp, no native scheduler event, no checkpoint change; native before, after and failure callbacks are
 * not simulated. Native ServiceCall and RunCommand messages keep their native handling in the
 * consumer. "Sent" is not "processed".
 */
final class TaskTrigger
{
    public const int MAX_MESSAGES = 100;
    public const float LOCK_BUDGET = 2.0;

    private readonly GuardedDispatch $guarded;
    private readonly IsolatedEvents $events;

    /**
     * @param array<string, bool>  $guardedBuses      bus service id => sender guard and action guard middleware integrated
     * @param list<string>         $allowedTransports transports a manual override may name
     * @param array<string, float> $operationTimeouts transport => declared operation budget in seconds
     */
    public function __construct(
        private readonly ScheduleInspector $inspector,
        private readonly InsightLocks $locks,
        private readonly AuditWriter $audit,
        MessageBusInterface $bus,
        private readonly SendersLocatorInterface $senders,
        SenderGuard $guard,
        private readonly SenderClassifier $classifier,
        private readonly RunIds $runIds,
        private readonly array $guardedBuses,
        private readonly ?string $defaultBus,
        private readonly ?PauseStore $pauses = null,
        private readonly bool $enabled = true,
        private readonly int $maxMessages = self::MAX_MESSAGES,
        private readonly ?string $defaultTransport = 'async',
        private readonly bool $allowTransportOverride = false,
        private readonly array $allowedTransports = [],
        private readonly bool $allowDynamicProviders = false,
        private readonly array $operationTimeouts = [],
        private readonly float $journalStepBudget = 7.0,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->guarded = new GuardedDispatch($bus, $guard);
        $this->events = new IsolatedEvents($dispatcher, $logger);
    }

    /**
     * Whether a task can be triggered manually at all (without generating its messages).
     */
    public function capability(string $schedule, string $task, ?string $transport = null): Capability
    {
        return $this->check($schedule, $task, $transport)[0];
    }

    public function trigger(string $schedule, string $task, ActionContext $context, ?string $transport = null): ActionResult
    {
        [$capability] = $this->check($schedule, $task, $transport);
        if (!$capability->isSupported()) {
            return new ActionResult(ActionStatus::Failed, $capability->reason ?? 'not_supported', details: ['capability' => $capability->state]);
        }
        try {
            $lock = $this->locks->acquire('schedule-trigger.'.PauseStore::scopeKey($schedule, $task), self::LOCK_BUDGET);
        } catch (LockUnavailable) {
            return new ActionResult(ActionStatus::Failed, 'lock_unavailable');
        }
        if (null === $lock) {
            return new ActionResult(ActionStatus::Failed, 'lock_timeout'); // a concurrent manual trigger of the task
        }
        try {
            return $this->locked($schedule, $task, $context, $transport, $lock);
        } finally {
            $this->locks->release($lock);
        }
    }

    private function locked(string $schedule, string $task, ActionContext $context, ?string $transport, LockInterface $lock): ActionResult
    {
        // 3. resolved again under the lock: the definition may have changed since the capability check
        [$capability, $resolved] = $this->check($schedule, $task, $transport);
        if (!$capability->isSupported() || null === $resolved) {
            return new ActionResult(ActionStatus::Failed, $capability->reason ?? 'not_supported');
        }
        if (!$this->locks->confirm($lock)) {
            return new ActionResult(ActionStatus::Failed, 'lock_lost');
        }
        $view = $resolved['view'];
        $paused = $this->paused($schedule, $view->id);
        $runId = RunIds::newRunId();
        $now = Time::now();
        try {
            // 4. audit-first: nothing is generated or sent without the durable initial entry
            $actionId = $this->audit->begin('schedule_trigger', $context, 'schedule_task', $schedule.'#'.$view->id, null, ['schedule' => $schedule, 'task' => $view->id, 'run_id' => $runId, 'transport_override' => $transport, 'paused' => $paused]);
        } catch (AuditNotDurable) {
            return new ActionResult(ActionStatus::Failed, 'audit_not_durable');
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'audit_unavailable', details: ['error_class' => $e::class]);
        }
        $result = $this->generateAndSend($resolved['message'], $view, $runId, $now, $transport, $lock);
        $result = $result->withDetails(['run_id' => $runId, 'paused' => $paused]);
        $audit = $this->audit->complete($actionId, $result->status->auditStatus(), ['schedule' => $schedule, 'task' => $view->id, 'status' => $result->status->value, 'reason' => $result->reason, 'duplicate_possible' => $result->duplicatePossible] + $result->details, $this->logger);
        $result = $result->withAudit($actionId, $audit);
        $sent = \is_int($result->details['sent'] ?? null) ? $result->details['sent'] : 0;
        $this->events->dispatch(new ScheduleTriggeredEvent($actionId, $schedule, $view->id, $sent > 0 ? $runId : null, $result->status->value, $result->reason, $sent, $result->duplicatePossible, $context->actorIdentifier, $context->source));
        $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, 'schedule_trigger', $schedule, $view->id, $result->status->value, $result->reason, $audit, $result->duplicatePossible, [], $context->actorIdentifier, $context->source));

        return $result;
    }

    /**
     * 6. to 8.: bounded generation, complete validation before the first send, guarded sends.
     */
    private function generateAndSend(?RecurringMessage $recurring, TaskView $view, string $runId, \DateTimeImmutable $now, ?string $transport, LockInterface $lock): ActionResult
    {
        if (null === $recurring) {
            return new ActionResult(ActionStatus::Failed, 'unknown_task');
        }
        $messages = [];
        try {
            $context = new MessageContext($view->schedule, $view->nativeId, $recurring->getTrigger(), $now);
            foreach ($recurring->getMessages($context) as $message) {
                $messages[] = $message;
                if (\count($messages) > $this->maxMessages) {
                    return new ActionResult(ActionStatus::Failed, 'message_limit_exceeded', details: ['limit' => $this->maxMessages, 'generated' => \count($messages)]);
                }
            }
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'provider_error', details: ['error_class' => $e::class, 'generated' => \count($messages)]);
        }
        if ([] === $messages) {
            return new ActionResult(ActionStatus::Failed, 'no_messages', details: ['generated' => 0]);
        }
        $prepared = [];
        foreach ($messages as $index => $message) {
            $envelope = $this->prepare($message, $transport);
            $refusal = $this->validate($envelope);
            if (null !== $refusal) {
                return $refusal->withDetails(['generated' => \count($messages), 'message_index' => $index, 'sent' => 0]); // nothing sent
            }
            $prepared[] = $envelope;
        }
        $sent = 0;
        $senders = [];
        foreach ($prepared as $envelope) {
            if (!$this->locks->confirm($lock)) {
                // no further send after the lost lock [tech-decisions/TD-059]
                return 0 === $sent
                    ? new ActionResult(ActionStatus::Failed, 'lock_lost', details: ['generated' => \count($prepared), 'sent' => 0])
                    : new ActionResult(ActionStatus::Partial, 'lock_lost_during_action', details: ['generated' => \count($prepared), 'sent' => $sent, 'senders' => $senders]);
            }
            $run = $this->runIds->issue(new ScheduleRunStamp($runId, $view->schedule, $view->id, Time::toMs($now), true, $view->idSource));
            $result = $this->guarded->dispatch($envelope, $run, new TraceStamp(Uuid::v7()->toRfc4122(), Time::nowMs()));
            if (ActionStatus::Success !== $result->status) {
                $details = ['generated' => \count($prepared), 'sent' => $sent, 'senders' => $senders] + $result->details;
                if (0 === $sent) {
                    return new ActionResult($result->status, $result->reason, null, null, $result->duplicatePossible, $details);
                }

                // earlier messages were sent: partial when this one surely was not, otherwise unknown
                return ActionStatus::Failed === $result->status
                    ? new ActionResult(ActionStatus::Partial, $result->reason, null, null, false, $details)
                    : new ActionResult(ActionStatus::Unknown, $result->reason, null, null, true, $details);
            }
            ++$sent;
            $sentTo = \is_array($result->details['senders'] ?? null) ? array_filter($result->details['senders'], \is_string(...)) : [];
            $senders = array_values(array_unique([...$senders, ...$sentTo]));
        }

        return new ActionResult(ActionStatus::Success, 'triggered', details: ['generated' => \count($prepared), 'sent' => $sent, 'senders' => $senders]);
    }

    /**
     * Envelope of one generated message without native scheduler or receive state; the target follows the binding
     * priority: explicit task transports, regular asynchronous routing, configured fallback [tech-decisions/TD-068].
     */
    private function prepare(object $message, ?string $transport): Envelope
    {
        $explicit = [];
        if ($message instanceof RedispatchMessage) {
            $explicit = array_values(array_filter((array) $message->transportNames, static fn (mixed $name): bool => \is_string($name) && '' !== $name));
            $message = $message->envelope;
        }
        $envelope = Envelope::wrap($message)
            ->withoutAll(ScheduledStamp::class)
            ->withoutAll(RedispatchStamp::class)
            ->withoutAll(ReceivedStamp::class)
            ->withoutAll(ScheduleRunStamp::class)
            ->withoutAll(TraceStamp::class)
            ->withoutAll(ActionDispatchStamp::class);
        if (null !== $transport) {
            return $envelope->withoutAll(TransportNamesStamp::class)->with(new TransportNamesStamp([$transport]));
        }
        if ([] !== $explicit) {
            return $envelope->withoutAll(TransportNamesStamp::class)->with(new TransportNamesStamp($explicit));
        }
        if (null !== $envelope->last(TransportNamesStamp::class)) {
            return $envelope;
        }
        try {
            $routed = [] !== iterator_to_array($this->senders->getSenders($envelope), false);
        } catch (\Throwable) {
            $routed = false;
        }

        return $routed || null === $this->defaultTransport ? $envelope : $envelope->with(new TransportNamesStamp([$this->defaultTransport]));
    }

    /**
     * 7. Routing pre-check of one prepared envelope with the native senders locator and the E3 sender rules; the
     * SenderGuard checks the actual list again before the first send.
     */
    private function validate(Envelope $envelope): ?ActionResult
    {
        $bus = $envelope->last(BusNameStamp::class)?->getBusName() ?? $this->defaultBus;
        if (null === $bus || !($this->guardedBuses[$bus] ?? false)) {
            return new ActionResult(ActionStatus::Failed, 'sender_guard_unavailable', details: ['bus' => $bus]);
        }
        try {
            $assessment = $this->classifier->assess($this->senders->getSenders($envelope), $envelope);
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'routing_error', details: ['error_class' => $e::class]);
        }
        if (!$assessment['allowed']) {
            return new ActionResult(ActionStatus::Failed, $assessment['reason'] ?? 'no_route', details: ['routing' => ['bus' => $bus, 'senders' => $assessment['senders']]]);
        }
        foreach ($assessment['connections'] as $connection) {
            if ($connection->isTransactionActive()) {
                return new ActionResult(ActionStatus::Failed, 'target_transaction_open');
            }
        }
        if (!$this->leaseCovers(array_column($assessment['senders'], 'alias'))) {
            return new ActionResult(ActionStatus::Failed, 'lease_not_safe');
        }

        return null;
    }

    /**
     * @return array{0: Capability, 1: ?array{view: TaskView, message: ?RecurringMessage}}
     */
    private function check(string $schedule, string $task, ?string $transport): array
    {
        $base = $this->baseCapability($transport);
        if (!$base->isSupported()) {
            return [$base, null];
        }
        $resolved = $this->inspector->resolveTask($schedule, $task);
        if ('resolved' !== $resolved['status'] || null === $resolved['view']) {
            return [Capability::unavailable($resolved['status']), null];
        }
        $view = $resolved['view'];
        $forTask = $this->taskCapability($view);
        if (!$forTask->isSupported()) {
            return [$forTask, null];
        }

        return [Capability::supported(), ['view' => $view, 'message' => $resolved['message']]];
    }

    /**
     * Conditions independent of the task: trigger enabled, guarded default bus, allowed transport override, usable
     * lock store and a lease above the journal steps. Shared by the trigger and the diagnostics.
     */
    public function baseCapability(?string $transport = null): Capability
    {
        if (!$this->enabled) {
            return Capability::disabled('trigger_disabled');
        }
        if (null === $this->defaultBus || !($this->guardedBuses[$this->defaultBus] ?? false)) {
            return Capability::disabled('sender_guard_unavailable');
        }
        if (null !== $transport && (!$this->allowTransportOverride || !\in_array($transport, $this->allowedTransports, true))) {
            return Capability::disabled('transport_override_not_allowed');
        }
        $store = $this->locks->storeInfo();
        if (!$store->usable()) {
            return Capability::disabled('lock_store_unavailable');
        }
        if ($store->expiring() && $this->journalStepBudget >= $this->locks->lease()) {
            return Capability::disabled('lease_not_safe');
        }

        return Capability::supported();
    }

    /**
     * Conditions of an inspected task: unambiguous, not excluded, dynamic providers only with the opt-in. Shared by the
     * trigger and the diagnostics; the routing of the generated messages is checked only by the trigger itself.
     */
    public function taskCapability(TaskView $view): Capability
    {
        if ($view->ambiguous) {
            return Capability::unavailable('ambiguous_task');
        }
        if ($view->excluded) {
            return Capability::disabled('task_excluded');
        }
        if ($view->isDynamic() && !$this->allowDynamicProviders) {
            return Capability::disabled('dynamic_provider_not_allowed');
        }

        return Capability::supported();
    }

    /**
     * Suitability of one configured target transport (fallback or allowed override) under the send rules of the
     * manual retry: the native senders locator selects it by name, the sender classifier assesses it. No message is
     * generated, routed by class or sent.
     *
     * @return array{allowed: bool, reason: string}
     */
    public function transportAssessment(string $transport): array
    {
        $probe = new Envelope(new \stdClass(), [new TransportNamesStamp([$transport])]);
        try {
            $assessment = $this->classifier->assess($this->senders->getSenders($probe), $probe);
        } catch (\Throwable) {
            return ['allowed' => false, 'reason' => 'unknown_transport'];
        }
        if (!$assessment['allowed']) {
            return ['allowed' => false, 'reason' => $assessment['reason']];
        }

        return $this->leaseCovers([$transport]) ? ['allowed' => true, 'reason' => 'allowed'] : ['allowed' => false, 'reason' => 'lease_not_safe'];
    }

    /**
     * @return array{enabled: bool, default_transport: ?string, allow_transport_override: bool, allowed_transports: list<string>, max_messages: int, allow_dynamic_providers: bool}
     */
    public function settings(): array
    {
        return [
            'enabled' => $this->enabled,
            'default_transport' => $this->defaultTransport,
            'allow_transport_override' => $this->allowTransportOverride,
            'allowed_transports' => $this->allowedTransports,
            'max_messages' => $this->maxMessages,
            'allow_dynamic_providers' => $this->allowDynamicProviders,
        ];
    }

    /**
     * Lease rule of an expiring lock store [tech-decisions/TD-117]: every target needs a declared operation budget
     * below the lease, as well as the journal steps.
     *
     * @param list<string> $targets
     */
    private function leaseCovers(array $targets): bool
    {
        $store = $this->locks->storeInfo();
        if (!$store->expiring()) {
            return true;
        }
        $lease = $this->locks->lease();
        if ($this->journalStepBudget >= $lease) {
            return false;
        }
        $sum = 0.0;
        foreach ($targets as $target) {
            if (!isset($this->operationTimeouts[$target])) {
                return false;
            }
            $sum += $this->operationTimeouts[$target];
        }

        return $sum < $lease;
    }

    private function paused(string $schedule, string $task): bool
    {
        try {
            return null !== $this->pauses && $this->pauses->decide($schedule, $task)->paused;
        } catch (\Throwable) {
            return false;
        }
    }
}
