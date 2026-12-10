<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Read-only inspection of the native schedules: registered schedules, their tasks, effective task ids, triggers and
 * the next regular run dates [tech-decisions/TD-069].
 *
 * Unavoidable calls, documented: the provider's getSchedule() once per schedule and inspection, and for every task
 * the getId() of its message provider and the string form of its trigger, from which the native task id is built;
 * providers, message providers and triggers must therefore be free of business side effects. Never called: message
 * factories (the messages of callback and own message providers) and the next-date logic of callback and own
 * triggers; static providers are only read, dynamic ones are "not inspectable". Task ids: the shared rule of
 * TaskIds::ofTask(); duplicate effective ids within a schedule are ambiguous, and task actions on them are refused.
 * No persistent task registry.
 */
final class ScheduleInspector
{
    /**
     * @param list<string> $scheduleNames registered native schedules
     * @param list<string> $excludedTasks entries "<schedule>" or "<schedule>:<task id>" excluded from manual triggers
     */
    public function __construct(
        private readonly ContainerInterface $providers,
        private readonly array $scheduleNames,
        private readonly SchedulerReceivers $receivers,
        private readonly ?PauseStore $pauses = null,
        private readonly array $excludedTasks = [],
        private readonly int $nextRuns = 5,
    ) {
    }

    /**
     * @return list<string>
     */
    public function scheduleNames(): array
    {
        return $this->scheduleNames;
    }

    /**
     * @return list<ScheduleView>
     */
    public function inspect(?string $only = null): array
    {
        $pauses = $this->pauseRows();
        $views = [];
        foreach ($this->scheduleNames as $name) {
            if (null === $only || $only === $name) {
                $views[] = $this->view($name, $pauses[$name] ?? [], null !== $pauses);
            }
        }

        return $views;
    }

    public function schedule(string $name): ScheduleView
    {
        if (!\in_array($name, $this->scheduleNames, true)) {
            return new ScheduleView($name, ScheduleView::NOT_REGISTERED, null, null, false, false, false, [], [], []);
        }

        $pauses = $this->pauseRows();

        return $this->view($name, $pauses[$name] ?? [], null !== $pauses);
    }

    /**
     * Resolves one task for an action (manual trigger, task pause): the view and the native recurring message.
     *
     * @return array{status: string, view: ?TaskView, message: ?RecurringMessage, schedule: ?ScheduleView}
     */
    public function resolveTask(string $schedule, string $taskId): array
    {
        if (!\in_array($schedule, $this->scheduleNames, true)) {
            return ['status' => 'unknown_schedule', 'view' => null, 'message' => null, 'schedule' => null];
        }
        [$view, $messages] = $this->resolve($schedule, [], true);
        if (ScheduleView::RESOLVED !== $view->status) {
            return ['status' => 'provider_unavailable', 'view' => null, 'message' => null, 'schedule' => $view];
        }
        $matches = array_values(array_filter($view->tasks, static fn (TaskView $task): bool => $task->id === $taskId));
        if ([] === $matches) {
            return ['status' => 'unknown_task', 'view' => null, 'message' => null, 'schedule' => $view];
        }
        if (\count($matches) > 1 || $matches[0]->ambiguous) {
            return ['status' => 'ambiguous_task', 'view' => $matches[0], 'message' => null, 'schedule' => $view];
        }

        return ['status' => 'resolved', 'view' => $matches[0], 'message' => $messages[$matches[0]->nativeId] ?? null, 'schedule' => $view];
    }

    /**
     * @param list<PauseRow> $pauses
     */
    private function view(string $name, array $pauses, bool $pausesKnown): ScheduleView
    {
        return $this->resolve($name, $pauses, $pausesKnown)[0];
    }

    /**
     * @param list<PauseRow> $pauses
     *
     * @return array{0: ScheduleView, 1: array<string, RecurringMessage>}
     */
    private function resolve(string $name, array $pauses, bool $pausesKnown): array
    {
        $receiver = array_search($name, $this->receivers->all(), true);
        $receiver = \is_string($receiver) ? $receiver : null;
        try {
            $provider = $this->providers->get($name);
            if (!$provider instanceof ScheduleProviderInterface) {
                throw new \UnexpectedValueException('No schedule provider.');
            }
            $schedule = $provider->getSchedule(); // the only call into the provider (documented)
            $messages = [];
            $tasks = [];
            $now = Time::now();
            foreach ($schedule->getRecurringMessages() as $recurring) {
                $messages[$recurring->getId()] = $recurring;
                $tasks[] = $this->task($name, $recurring, $now);
            }
        } catch (\Throwable $e) {
            return [new ScheduleView($name, ScheduleView::PROVIDER_ERROR, $e::class, $receiver, false, false, false, [], $pauses, [], $pausesKnown), []];
        }
        $tasks = self::markAmbiguous($tasks);
        $known = array_map(static fn (TaskView $task): string => $task->id, $tasks);
        $orphans = [];
        foreach ($pauses as $pause) {
            if (null !== $pause->taskId && !\in_array($pause->taskId, $known, true)) {
                $orphans[] = $pause->taskId; // only against a successfully resolved definition [tech-decisions/TD-071]
            }
        }

        return [new ScheduleView($name, ScheduleView::RESOLVED, null, $receiver, null !== $schedule->getState(), null !== $schedule->getLock(), $schedule->shouldProcessOnlyLastMissedRun(), $tasks, $pauses, $orphans, $pausesKnown), $messages];
    }

    private function task(string $schedule, RecurringMessage $recurring, \DateTimeImmutable $now): TaskView
    {
        $nativeId = $recurring->getId();
        $trigger = $recurring->getTrigger();
        $provider = $recurring->getProvider();
        $static = $provider instanceof StaticMessageProvider;
        $classes = [];
        $transport = [];
        $context = new MessageContext($schedule, $nativeId, $trigger, $now);
        if ($static) {
            foreach ($provider->getMessages($context) as $message) {
                if ($message instanceof RedispatchMessage) {
                    $transport = [...$transport, ...array_values(array_filter((array) $message->transportNames, 'is_string'))];
                    $message = $message->envelope;
                }
                if ($message instanceof Envelope) {
                    $message = $message->getMessage();
                }
                $classes[] = $message::class;
            }
        }
        $identity = TaskIds::ofTask($recurring, $context);
        $id = $identity['id'];
        $source = $identity['source'];
        $invalid = $identity['invalid'];
        $next = NextRuns::compute($trigger, $now, $this->nextRuns);
        $excluded = \in_array($schedule, $this->excludedTasks, true) || \in_array($schedule.':'.$id, $this->excludedTasks, true);

        return new TaskView(
            $schedule,
            $id,
            $source,
            $nativeId,
            $invalid,
            $identity['contradictory'], // contradictory explicit ids within one task
            $static ? TaskView::PROVIDER_STATIC : TaskView::PROVIDER_DYNAMIC,
            array_values(array_unique($classes)),
            array_values(array_unique($transport)),
            self::describe($trigger),
            NextRuns::timezone($trigger),
            $next['jitter_seconds'],
            $next['state'],
            $next['reason'],
            $next['dates'],
            $excluded,
        );
    }

    /**
     * @param list<TaskView> $tasks
     *
     * @return list<TaskView>
     */
    private static function markAmbiguous(array $tasks): array
    {
        $counts = array_count_values(array_map(static fn (TaskView $task): string => $task->id, $tasks));

        return array_map(static fn (TaskView $task): TaskView => ($counts[$task->id] ?? 0) > 1 && !$task->ambiguous
            ? new TaskView($task->schedule, $task->id, $task->idSource, $task->nativeId, $task->explicitIdInvalid, true, $task->provider, $task->messageClasses, $task->transports, $task->trigger, $task->timezone, $task->jitterSeconds, $task->nextRunsState, $task->nextRunsReason, $task->nextRuns, $task->excluded)
            : $task, $tasks);
    }

    private static function describe(TriggerInterface $trigger): string
    {
        try {
            return mb_substr((string) $trigger, 0, 255);
        } catch (\Throwable) {
            return $trigger::class;
        }
    }

    /**
     * Entries of excluded_tasks that match no registered schedule and no task of a resolved schedule (e.g. a native id
     * that changed with the definition): such an entry excludes nothing. Entries of a schedule whose definition could
     * not be resolved are not judged.
     *
     * @param list<ScheduleView> $views the views of one inspection
     *
     * @return list<string>
     */
    public function unmatchedExclusions(array $views): array
    {
        $unmatched = [];
        foreach (array_values(array_unique($this->excludedTasks)) as $entry) {
            if (\in_array($entry, $this->scheduleNames, true)) {
                continue; // a whole schedule
            }
            $candidates = array_values(array_filter($views, static fn (ScheduleView $view): bool => str_starts_with($entry, $view->name.':')));
            if (array_any($candidates, static fn (ScheduleView $view): bool => ScheduleView::RESOLVED !== $view->status)) {
                continue; // not judged without a resolved definition
            }
            $matched = array_any($candidates, static fn (ScheduleView $view): bool => array_any($view->tasks, static fn (TaskView $task): bool => $entry === $view->name.':'.$task->id));
            if (!$matched) {
                $unmatched[] = $entry;
            }
        }

        return $unmatched;
    }

    /**
     * Stored pauses of schedules that are not registered (any more): shown separately, never deleted automatically;
     * a missing registration is no proof that the schedule was removed for good [tech-decisions/TD-071].
     *
     * @return list<PauseRow>
     */
    public function unregisteredPauses(): array
    {
        $rows = [];
        foreach ($this->pauseRows() ?? [] as $schedule => $pauses) {
            if (!\in_array($schedule, $this->scheduleNames, true)) {
                $rows = [...$rows, ...$pauses];
            }
        }

        return $rows;
    }

    /**
     * @return ?array<string, list<PauseRow>> null when the pause store cannot be read (pause state unknown)
     */
    private function pauseRows(): ?array
    {
        if (null === $this->pauses) {
            return [];
        }
        try {
            $rows = [];
            foreach ($this->pauses->all() as $row) {
                $rows[$row->scheduleName][] = $row;
            }

            return $rows;
        } catch (\Throwable) {
            return null;
        }
    }
}
