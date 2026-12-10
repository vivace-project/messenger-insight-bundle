<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Diagnostics;

use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Scheduling\NextRuns;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\PauseRow;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;
use Vivace\MessengerInsightBundle\Scheduling\TaskView;

/**
 * Capability report of the scheduler integration for the Doctor command: recognized schedules and
 * tasks, ambiguous or invalid task ids, dynamic providers, next dates that cannot be determined reliably, pause store
 * state, pause and trigger capability with the refusal reason, sender and lock suitability and the observation limits.
 *
 * Pure read model: it calls getSchedule() once per schedule like every inspection, but never a message factory, a
 * dynamic provider, a handler or a send; the routing of generated messages is checked only by the trigger itself.
 *
 * @internal
 */
final class SchedulerDiagnostics
{
    public function __construct(
        private readonly ScheduleInspector $inspector,
        private readonly PauseManager $pauses,
        private readonly PauseStore $store,
        private readonly InsightLocks $locks,
        private readonly ?TaskTrigger $trigger,
        private readonly int $pauseCacheTtl,
        private readonly string $initialFailureStrategy,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $base = $this->trigger?->baseCapability();
        $schedules = [];
        $views = $this->inspector->inspect();
        foreach ($views as $view) {
            $tasks = [];
            foreach ($view->tasks as $task) {
                $tasks[] = ['id' => $task->id] + $this->task($task); // a list: ambiguous ids occur more than once
            }
            $schedules[$view->name] = [
                'status' => $view->status,
                'error_class' => $view->errorClass,
                'receiver' => $view->receiver,
                'stateful' => $view->stateful,
                'locked' => $view->locked,
                'tasks' => $tasks,
                'ambiguous_tasks' => array_values(array_unique(array_map(static fn (TaskView $t): string => $t->id, array_filter($view->tasks, static fn (TaskView $t): bool => $t->ambiguous)))),
                'invalid_explicit_ids' => array_values(array_map(static fn (TaskView $t): string => $t->nativeId, array_filter($view->tasks, static fn (TaskView $t): bool => $t->explicitIdInvalid))),
                'dynamic_tasks' => array_values(array_map(static fn (TaskView $t): string => $t->id, array_filter($view->tasks, static fn (TaskView $t): bool => $t->isDynamic()))),
                'pauses' => \count($view->pauses),
                'orphan_pauses' => $view->orphanPauses,
                'pause_store' => $this->store->readState($view->name),
            ];
        }
        $lockStore = $this->locks->storeInfo();
        $pause = $this->pauses->capability();
        try {
            $this->store->all(1);
            $readable = ['readable' => true, 'error_class' => null];
        } catch (\Throwable $e) {
            // the inspection shows no pauses then; the outage is reported here
            $readable = ['readable' => false, 'error_class' => $e::class];
        }

        return [
            'status' => 'available',
            'schedules' => $schedules,
            'unmatched_exclusions' => $this->inspector->unmatchedExclusions($views),
            'unregistered_pauses' => array_map(static fn (PauseRow $p): array => ['schedule' => $p->scheduleName, 'task' => $p->taskId], $this->inspector->unregisteredPauses()),
            'pause' => [
                'capability' => $pause->state,
                'reason' => $pause->reason,
                'store' => $readable,
                'state_known' => array_all($views, static fn ($view): bool => $view->pausesKnown),
                'cache_ttl' => $this->pauseCacheTtl,
                'failure_strategy' => 'last_known',
                'initial_failure_strategy' => $this->initialFailureStrategy,
            ],
            'trigger' => null === $this->trigger || null === $base
                ? ['capability' => 'disabled', 'reason' => 'transport_runtime_disabled']
                : ['capability' => $base->state, 'reason' => $base->reason] + $this->trigger->settings() + ['transports' => $this->transports()],
            'locks' => [
                'kind' => $lockStore->kind,
                'usable' => $lockStore->usable(),
                'expiring' => $lockStore->expiring(),
                'single_host' => $lockStore->singleHost(),
                'lease' => $this->locks->lease(),
            ],
            'observation_limits' => [
                'run_id_only_for_observed_native_triggerings',
                'pause_acts_only_in_the_original_scheduler_step',
                'pause_cache_delays_the_effect',
                'message_factory_may_run_before_a_pause_skip',
                'other_pre_run_listeners_and_callbacks_not_suppressed',
                'manual_trigger_simulates_no_native_scheduler_event',
                'triggered_means_sent_not_processed',
                'run_history_is_observed_not_complete',
                'next_runs_are_no_catch_up_queue',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function task(TaskView $task): array
    {
        $capability = $this->trigger?->taskCapability($task);

        return [
            'id_source' => $task->idSource,
            'provider' => $task->provider,
            'trigger' => $task->trigger,
            'next_runs' => $task->nextRunsState,
            'next_runs_reason' => NextRuns::COMPUTED === $task->nextRunsState ? null : $task->nextRunsReason,
            'jitter_seconds' => $task->jitterSeconds,
            'excluded' => $task->excluded,
            'trigger_capability' => null === $capability ? null : ['capability' => $capability->state, 'reason' => $capability->reason],
        ];
    }

    /**
     * Fallback transport and allowed override transports with their sender suitability.
     *
     * @return array<string, array{allowed: bool, reason: string}>
     */
    private function transports(): array
    {
        if (null === $this->trigger) {
            return [];
        }
        $settings = $this->trigger->settings();
        $names = array_values(array_unique(array_filter([$settings['default_transport'], ...$settings['allowed_transports']], static fn (?string $n): bool => null !== $n)));
        $result = [];
        foreach ($names as $name) {
            $result[$name] = $this->trigger->transportAssessment($name);
        }

        return $result;
    }
}
