<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Local, NonSendable marker of a dispatch made by an Insight administrative action [tech-decisions/TD-050]: the sender
 * guard
 * validates the complete selected sender list of exactly this dispatch before the first send, the guard middleware
 * refuses its synchronous handling. Never transported, no public API.
 *
 * @internal
 */
final readonly class ActionDispatchStamp implements NonSendableStampInterface, InsightStampInterface
{
    public function __construct(
        public string $token,
    ) {
    }
}
