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
 * Dispatched after a pause scope was removed (exactly the own scope; a schedule resume keeps task pauses). Listener
 * exceptions are caught and logged; they never repeat or reclassify the action. Best effort.
 */
final readonly class ScheduleResumedEvent
{
    public function __construct(
        public string $actionId,
        public string $schedule,
        public ?string $taskId,
        public string $actorIdentifier,
        public ActionSource $source,
        public ?string $batchActionId = null,
    ) {
    }
}
