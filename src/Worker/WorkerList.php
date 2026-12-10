<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

/**
 * Result of reading the worker registry [tech-decisions/TD-041]. An empty list is only "no worker" with state ok;
 * index_missing and
 * unavailable mean unknown, not empty. Referenced entries that are missing are listed separately ("unknown (entry
 * missing)"). Sorted by host and start time.
 */
final readonly class WorkerList
{
    /**
     * @param list<WorkerView> $workers
     * @param list<string>     $missingIds referenced in the index without a readable entry (expired, stopped, corrupt)
     */
    public function __construct(
        public RegistryState $state,
        public array $workers,
        public array $missingIds,
        public bool $truncated,
        public int $readAtMs,
    ) {
    }

    /**
     * Whether the list may be read as complete as far as the registry knows (state ok); still no guarantee that every
     * running worker registered [tech-decisions/TD-041].
     */
    public function isKnownComplete(): bool
    {
        return RegistryState::Ok === $this->state;
    }
}
