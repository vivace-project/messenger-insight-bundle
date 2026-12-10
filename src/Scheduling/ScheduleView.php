<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

/**
 * Inspected schedule. status: resolved, provider_error (the provider threw; no statement about its tasks) or
 * not_registered. Pauses are the stored rows of this schedule, including expired ones and pauses of tasks that are no
 * longer in a resolved definition (orphans, never deleted automatically). pausesKnown is false when the pause store
 * could not be read: the pause state is unknown, not "no pause".
 */
final readonly class ScheduleView
{
    public const string RESOLVED = 'resolved';
    public const string PROVIDER_ERROR = 'provider_error';
    public const string NOT_REGISTERED = 'not_registered';

    /**
     * @param list<TaskView> $tasks
     * @param list<PauseRow> $pauses
     * @param list<string>   $orphanPauses task ids of pauses without a task in the resolved definition
     */
    public function __construct(
        public string $name,
        public string $status,
        public ?string $errorClass,
        public ?string $receiver,
        public bool $stateful,
        public bool $locked,
        public bool $onlyLastMissedRun,
        public array $tasks,
        public array $pauses,
        public array $orphanPauses,
        public bool $pausesKnown = true,
    ) {
    }

    /**
     * Whether a task missing from this definition is proven absent: the definition resolved with at least one task, every
     * task has a static message provider and an unambiguous, valid id. A provider error, a dynamic message provider or an ambiguous id
     * is no proof that a task was removed for good [tech-decisions/TD-071].
     */
    public function provesTaskAbsence(): bool
    {
        if (self::RESOLVED !== $this->status || [] === $this->tasks) {
            return false; // an empty definition may be temporary (feature flag, configuration)
        }
        foreach ($this->tasks as $task) {
            if (TaskView::PROVIDER_STATIC !== $task->provider || $task->ambiguous || $task->explicitIdInvalid) {
                return false;
            }
        }

        return true;
    }

    public function task(string $id): ?TaskView
    {
        foreach ($this->tasks as $task) {
            if ($task->id === $id) {
                return $task;
            }
        }

        return null;
    }
}
