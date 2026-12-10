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
 * Dispatched after a successful manual retry action: the copy was sent through the safeguarded current
 * routing and the original was removed. A successful dispatch is no successful handler. Only filtered data, no message
 * object. Listener exceptions are caught and logged; they never repeat or reclassify the action. Best effort.
 */
final readonly class MessageRetriedEvent
{
    /**
     * @param list<string> $sentTo aliases of the senders that received the copy
     */
    public function __construct(
        public string $actionId,
        public string $transport,
        public string $messageId,
        public ?string $traceId,
        public array $sentTo,
        public string $actorIdentifier,
        public ActionSource $source,
        public ?string $batchActionId = null,
    ) {
    }
}
