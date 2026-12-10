<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Event;

use Vivace\MessengerInsightBundle\Audit\ActionSource;

/**
 * Dispatched when a manual task trigger is completed, with its result: an Insight event, no native scheduler event
 * (no PreRunEvent, PostRunEvent or callback is simulated). "sent" means dispatched to the selected asynchronous
 * senders, not processed. Only filtered data, no message object. Listener exceptions are caught and logged; they never
 * repeat or reclassify the action. Best effort.
 */
final readonly class ScheduleTriggeredEvent
{
    public function __construct(
        public string $actionId,
        public string $schedule,
        public string $taskId,
        public ?string $runId,
        public string $status,
        public string $reason,
        public int $sent,
        public bool $duplicatePossible,
        public string $actorIdentifier,
        public ActionSource $source,
    ) {
    }
}
