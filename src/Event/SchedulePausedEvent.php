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
 * Dispatched after a pause was stored: created, updated (active pause; start and counters kept) or renewed (new
 * generation after expiry). An Insight event, no native scheduler event. Listener exceptions are caught and logged;
 * they never repeat or reclassify the action. Best effort.
 */
final readonly class SchedulePausedEvent
{
    public function __construct(
        public string $actionId,
        public string $schedule,
        public ?string $taskId,
        public string $change,
        public ?\DateTimeImmutable $resumeAt,
        public string $actorIdentifier,
        public ActionSource $source,
    ) {
    }
}
