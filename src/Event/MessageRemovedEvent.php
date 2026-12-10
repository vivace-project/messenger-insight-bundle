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
 * Dispatched after a successful remove action: the stored transport entry is gone (confirmed by a
 * renewed read). A handler that was already running is not interrupted. Only filtered data. Listener exceptions are
 * caught and logged; they never repeat or reclassify the action. Best effort.
 */
final readonly class MessageRemovedEvent
{
    public function __construct(
        public string $actionId,
        public string $transport,
        public string $messageId,
        public ?string $traceId,
        public string $actorIdentifier,
        public ActionSource $source,
        public ?string $batchActionId = null,
    ) {
    }
}
