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
 * Not routed: handled directly on the bus, synchronous tracking opt-in.
 */
#[Tracked(sync: true)]
final readonly class SyncMessage
{
    public function __construct(
        public string $id,
        public bool $fail = false,
        public bool $dispatchChild = false,
        public bool $childFails = false,
    ) {
    }
}
