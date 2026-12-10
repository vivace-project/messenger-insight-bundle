<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

use Vivace\MessengerInsightBundle\Attribute\Tracked;

/**
 * Routed to sync:// with synchronous tracking opt-in.
 */
#[Tracked(sync: true)]
final readonly class SyncTransportMessage
{
    public function __construct(public string $id, public int $failTimes = 0)
    {
    }
}
