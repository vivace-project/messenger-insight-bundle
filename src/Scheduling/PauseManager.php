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
use Vivace\MessengerInsightBundle\Action\ActionResult;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\IsolatedEvents;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\AuditNotDurable;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\SchedulePausedEvent;
use Vivace\MessengerInsightBundle\Event\ScheduleResumedEvent;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockUnavailable;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Transport\Capability;

/**
 * Pause and resume of schedules and tasks: the only mutating path, shared by backend, CLI and direct PHP calls
 * [tech-decisions/TD-067].
 *
 * Order: validation (registered schedule; a task must resolve unambiguously), lock of the scope with confirmation,
 * durable independent audit entry before the change, change, audit completion, events. Without safe persistence the
 * action is not successful: a failed write is "failed", an unconfirmed one "unknown". Re-pausing an active pause keeps
 * its start and counters; after expiry a new generation starts. Resume removes exactly the own scope (a schedule
 * resume keeps task pauses). Changes reach other processes within the pause cache TTL (no immediate global effect).
 */
final class PauseManager
{
    public const float LOCK_BUDGET = 2.0;
    public const int RESUME_ALL_LIMIT = 1000;

    private readonly IsolatedEvents $events;

    public function __construct(
        private readonly PauseStore $store,
        private readonly ScheduleInspector $inspector,
        private readonly InsightLocks $locks,
        private readonly AuditWriter $audit,
        private readonly float $journalStepBudget = 7.0,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->events = new IsolatedEvents($dispatcher, $logger);
    }

    /**
     * Whether pause and resume can be executed safely at all (lock store and lease).
     */
    public function capability(): Capability
    {
        $store = $this->locks->storeInfo();
        if (!$store->usable()) {
            return Capability::disabled('lock_store_unavailable');
        }
        if ($store->expiring() && $this->journalStepBudget >= $this->locks->lease()) {
            return Capability::disabled('lease_not_safe'); // each journal step between two confirmations below the lease
        }

        return Capability::supported();
    }

    public function pause(string $schedule, ?string $task, ActionContext $context, ?\DateTimeImmutable $resumeAt = null): ActionResult
    {
        $refusal = $this->validatePause($schedule, $task, $resumeAt);
        if (null !== $refusal) {
            return $refusal;
        }
        $resume = null === $resumeAt ? null : PauseStore::roundUp($resumeAt);

        return $this->locked('schedule_pause', $schedule, $task, $context, ['resume_at' => $resume?->format(\DATE_ATOM)], function () use ($schedule, $task, $context, $resume): ActionResult {
            $change = $this->store->pause($schedule, $task, $context->actorIdentifier, $context->reason, $resume);

            return new ActionResult(ActionStatus::Success, 'paused', details: ['change' => $change, 'resume_at' => $resume?->format(\DATE_ATOM)]);
        }, static fn (ActionResult $result, string $actionId): ?object => ActionStatus::Success === $result->status
            ? new SchedulePausedEvent($actionId, $schedule, $task, \is_string($result->details['change'] ?? null) ? $result->details['change'] : 'created', $resume, $context->actorIdentifier, $context->source)
            : null);
    }

    public function resume(string $schedule, ?string $task, ActionContext $context): ActionResult
    {
        if (!TaskIds::isValidScheduleName($schedule) || (null !== $task && !TaskIds::isValidExplicit($task) && !TaskIds::isValidNative($task))) {
            return new ActionResult(ActionStatus::Failed, 'invalid_scope');
        }
        // also for orphans: a pause of a removed task or schedule stays resumable
        try {
            if (null === $this->store->find($schedule, $task)) {
                return new ActionResult(ActionStatus::NotFound, 'not_paused');
            }
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'pause_store_unavailable', details: ['error_class' => $e::class]);
        }

        return $this->locked('schedule_resume', $schedule, $task, $context, [], fn (): ActionResult => $this->store->resume($schedule, $task)
            ? new ActionResult(ActionStatus::Success, 'resumed')
            : new ActionResult(ActionStatus::NotFound, 'not_paused'), static fn (ActionResult $result, string $actionId): ?object => ActionStatus::Success === $result->status
            ? new ScheduleResumedEvent($actionId, $schedule, $task, $context->actorIdentifier, $context->source)
            : null);
    }

    /**
     * Deliberately resumes every stored pause: one audit entry for the batch, every scope under its own lock.
     */
    public function resumeAll(ActionContext $context): ActionResult
    {
        $capability = $this->capability();
        if (!$capability->isSupported()) {
            return new ActionResult(ActionStatus::Failed, $capability->reason ?? 'not_supported');
        }
        try {
            $rows = $this->store->all(self::RESUME_ALL_LIMIT + 1);
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'pause_store_unavailable', details: ['error_class' => $e::class]);
        }
        try {
            $actionId = $this->audit->begin('batch_schedule_resume', $context, 'schedule', null, null, ['requested' => \count($rows)]);
        } catch (AuditNotDurable) {
            return new ActionResult(ActionStatus::Failed, 'audit_not_durable');
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'audit_unavailable', details: ['error_class' => $e::class]);
        }
        $more = \count($rows) > self::RESUME_ALL_LIMIT; // further pauses remain: never reported as complete
        $rows = \array_slice($rows, 0, self::RESUME_ALL_LIMIT);
        $counts = [];
        $results = [];
        foreach ($rows as $row) {
            $result = $this->resumeOne($row->scheduleName, $row->taskId);
            $counts[$result->status->value] = ($counts[$result->status->value] ?? 0) + 1;
            $results[] = ['schedule' => $row->scheduleName, 'task' => $row->taskId, 'status' => $result->status->value, 'reason' => $result->reason];
            if (ActionStatus::Success === $result->status) {
                $this->events->dispatch(new ScheduleResumedEvent($actionId, $row->scheduleName, $row->taskId, $context->actorIdentifier, $context->source, $actionId));
            }
        }
        $failed = \count($rows) - ($counts[ActionStatus::Success->value] ?? 0) - ($counts[ActionStatus::NotFound->value] ?? 0);
        $status = 0 === $failed ? ActionStatus::Success : (($counts[ActionStatus::Success->value] ?? 0) > 0 ? ActionStatus::Partial : ActionStatus::Failed);
        if ($more && ActionStatus::Success === $status) {
            $status = ActionStatus::Partial;
        }
        $audit = $this->audit->complete($actionId, $status->auditStatus(), ['counts' => $counts, 'items' => $results, 'more_remaining' => $more], $this->logger);
        $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, 'batch_schedule_resume', '', null, $status->value, $more ? 'limit_reached' : 'resumed_all', $audit, false, $counts, $context->actorIdentifier, $context->source));

        return new ActionResult($status, $more ? 'limit_reached' : 'resumed_all', $actionId, $audit, false, ['counts' => $counts, 'more_remaining' => $more]);
    }

    /**
     * Task pauses of registered schedules whose task is proven absent from the resolved definition and whose pause
     * showed no activity (start, last skip) for the minimum age. Pauses of unregistered schedules, of schedules with a
     * provider error or dynamic message providers, and schedule-wide pauses are never orphans [tech-decisions/TD-071].
     *
     * @return list<PauseRow>
     */
    public function orphanPauses(int $minAgeSeconds): array
    {
        $limit = Time::now()->modify('-'.$minAgeSeconds.' seconds');
        $orphans = [];
        foreach ($this->inspector->inspect() as $view) {
            if (!$view->pausesKnown || !$view->provesTaskAbsence()) {
                continue;
            }
            foreach ($view->pauses as $pause) {
                $activity = max($pause->pausedAt, $pause->lastSkippedAt ?? $pause->pausedAt);
                if (null !== $pause->taskId && null === $view->task($pause->taskId) && $activity < $limit) {
                    $orphans[] = $pause;
                }
            }
        }

        return $orphans;
    }

    /**
     * Deliberately removes the orphaned task pauses (explicit cleanup only): one audit entry for the batch, every scope
     * under its own lock and only when the stored pause is still the classified one.
     */
    public function resumeOrphans(ActionContext $context, int $minAgeSeconds): ActionResult
    {
        $capability = $this->capability();
        if (!$capability->isSupported()) {
            return new ActionResult(ActionStatus::Failed, $capability->reason ?? 'not_supported');
        }
        try {
            $orphans = $this->orphanPauses($minAgeSeconds);
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'pause_store_unavailable', details: ['error_class' => $e::class]);
        }
        if ([] === $orphans) {
            return new ActionResult(ActionStatus::NotFound, 'no_orphan_pauses'); // nothing to do, no audit entry
        }
        $more = \count($orphans) > self::RESUME_ALL_LIMIT; // further orphans remain: never reported as complete
        $orphans = \array_slice($orphans, 0, self::RESUME_ALL_LIMIT);
        try {
            $actionId = $this->audit->begin('orphan_pause_cleanup', $context, 'schedule', null, null, ['requested' => \count($orphans), 'min_age' => $minAgeSeconds]);
        } catch (AuditNotDurable) {
            return new ActionResult(ActionStatus::Failed, 'audit_not_durable');
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Failed, 'audit_unavailable', details: ['error_class' => $e::class]);
        }
        $counts = [];
        $results = [];
        foreach ($orphans as $row) {
            $result = $this->resumeOne($row->scheduleName, $row->taskId, $row);
            $counts[$result->status->value] = ($counts[$result->status->value] ?? 0) + 1;
            $results[] = ['schedule' => $row->scheduleName, 'task' => $row->taskId, 'status' => $result->status->value, 'reason' => $result->reason];
            if (ActionStatus::Success === $result->status) {
                $this->events->dispatch(new ScheduleResumedEvent($actionId, $row->scheduleName, $row->taskId, $context->actorIdentifier, $context->source, $actionId));
            }
        }
        $resumed = $counts[ActionStatus::Success->value] ?? 0;
        $failed = \count($orphans) - $resumed - ($counts[ActionStatus::NotFound->value] ?? 0);
        $status = 0 === $failed ? ActionStatus::Success : ($resumed > 0 ? ActionStatus::Partial : ActionStatus::Failed);
        if ($more && ActionStatus::Success === $status) {
            $status = ActionStatus::Partial;
        }
        $audit = $this->audit->complete($actionId, $status->auditStatus(), ['counts' => $counts, 'items' => $results, 'more_remaining' => $more], $this->logger);
        $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, 'orphan_pause_cleanup', '', null, $status->value, $more ? 'limit_reached' : 'orphans_resumed', $audit, false, $counts, $context->actorIdentifier, $context->source));

        return new ActionResult($status, $more ? 'limit_reached' : 'orphans_resumed', $actionId, $audit, false, ['counts' => $counts, 'items' => $results, 'more_remaining' => $more]);
    }

    /**
     * @param ?PauseRow $expected when given, the scope is only resumed while the stored pause is still this one
     */
    private function resumeOne(string $schedule, ?string $task, ?PauseRow $expected = null): ActionResult
    {
        $lock = null;
        try {
            $lock = $this->locks->acquire('schedule.'.PauseStore::scopeKey($schedule, $task), self::LOCK_BUDGET);
            if (null === $lock) {
                return new ActionResult(ActionStatus::Failed, 'lock_timeout');
            }
            if (!$this->locks->confirm($lock)) {
                return new ActionResult(ActionStatus::Failed, 'lock_lost');
            }

            if (null !== $expected) {
                // under the lock again the complete conservative proof: a resolved, static, unambiguous and non-empty
                // definition still without the task; otherwise (also on any doubt) the pause stays [tech-decisions/TD-071]
                try {
                    $view = $this->inspector->schedule($schedule);
                } catch (\Throwable) {
                    return new ActionResult(ActionStatus::Failed, 'not_orphaned');
                }
                if (null === $task || !$view->provesTaskAbsence() || null !== $view->task($task)) {
                    return new ActionResult(ActionStatus::Failed, 'not_orphaned');
                }
                try {
                    $current = $this->store->find($schedule, $task);
                } catch (\Throwable $e) {
                    return new ActionResult(ActionStatus::Failed, 'pause_store_unavailable', details: ['error_class' => $e::class]); // nothing changed
                }
                if (null === $current) {
                    return new ActionResult(ActionStatus::NotFound, 'not_paused');
                }
                if ($current->pausedAt->format('U.u') !== $expected->pausedAt->format('U.u') || $current->lastSkippedAt?->format('U.u') !== $expected->lastSkippedAt?->format('U.u')) {
                    return new ActionResult(ActionStatus::Failed, 'changed'); // a new pause generation or a new skip
                }
            }

            return $this->store->resume($schedule, $task) ? new ActionResult(ActionStatus::Success, 'resumed') : new ActionResult(ActionStatus::NotFound, 'not_paused');
        } catch (LockUnavailable) {
            return new ActionResult(ActionStatus::Failed, 'lock_unavailable');
        } catch (\Throwable $e) {
            return new ActionResult(ActionStatus::Unknown, 'persistence_unconfirmed', details: ['error_class' => $e::class]);
        } finally {
            if (null !== $lock) {
                $this->locks->release($lock);
            }
        }
    }

    private function validatePause(string $schedule, ?string $task, ?\DateTimeImmutable $resumeAt): ?ActionResult
    {
        if (!\in_array($schedule, $this->inspector->scheduleNames(), true)) {
            return new ActionResult(ActionStatus::Failed, 'unknown_schedule');
        }
        if (null !== $resumeAt && PauseStore::roundUp($resumeAt) <= Time::now()) {
            return new ActionResult(ActionStatus::Failed, 'resume_at_not_in_future');
        }
        if (null !== $task) {
            $resolved = $this->inspector->resolveTask($schedule, $task)['status'];
            if ('resolved' !== $resolved) {
                return new ActionResult(ActionStatus::Failed, $resolved); // unknown_task, ambiguous_task, provider_unavailable
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>                    $details
     * @param \Closure(): ActionResult                $mutation
     * @param \Closure(ActionResult, string): ?object $event
     */
    private function locked(string $action, string $schedule, ?string $task, ActionContext $context, array $details, \Closure $mutation, \Closure $event): ActionResult
    {
        $capability = $this->capability();
        if (!$capability->isSupported()) {
            return new ActionResult(ActionStatus::Failed, $capability->reason ?? 'not_supported');
        }
        try {
            $lock = $this->locks->acquire('schedule.'.PauseStore::scopeKey($schedule, $task), self::LOCK_BUDGET);
        } catch (LockUnavailable) {
            return new ActionResult(ActionStatus::Failed, 'lock_unavailable');
        }
        if (null === $lock) {
            return new ActionResult(ActionStatus::Failed, 'lock_timeout');
        }
        try {
            if (!$this->locks->confirm($lock)) {
                return new ActionResult(ActionStatus::Failed, 'lock_lost');
            }
            $target = null === $task ? $schedule : $schedule.'#'.$task;
            try {
                $actionId = $this->audit->begin($action, $context, null === $task ? 'schedule' : 'schedule_task', $target, null, ['schedule' => $schedule, 'task' => $task] + $details);
            } catch (AuditNotDurable) {
                return new ActionResult(ActionStatus::Failed, 'audit_not_durable'); // audit-first: nothing happened
            } catch (\Throwable $e) {
                return new ActionResult(ActionStatus::Failed, 'audit_unavailable', details: ['error_class' => $e::class]);
            }
            if (!$this->locks->confirm($lock)) {
                $result = new ActionResult(ActionStatus::Failed, 'lock_lost');
            } else {
                try {
                    $result = $mutation();
                } catch (PauseStoreUnavailable $e) {
                    $result = new ActionResult(ActionStatus::Failed, 'pause_store_unavailable', details: ['error_class' => $e::class]);
                } catch (ConcurrentPauseChange $e) {
                    $result = new ActionResult(ActionStatus::Failed, 'concurrent_change', details: ['error_class' => $e::class]);
                } catch (\Throwable $e) {
                    // the single statement may have been committed before the failure: not safely persisted, unknown
                    $result = new ActionResult(ActionStatus::Unknown, 'persistence_unconfirmed', details: ['error_class' => $e::class]);
                }
            }
            $audit = $this->audit->complete($actionId, $result->status->auditStatus(), ['schedule' => $schedule, 'task' => $task, 'status' => $result->status->value, 'reason' => $result->reason] + $result->details, $this->logger);
            $result = $result->withAudit($actionId, $audit);
            $specific = $event($result, $actionId);
            if (null !== $specific) {
                $this->events->dispatch($specific);
            }
            $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, $action, $schedule, $task, $result->status->value, $result->reason, $audit, false, [], $context->actorIdentifier, $context->source));

            return $result;
        } finally {
            $this->locks->release($lock);
        }
    }
}
