<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

/**
 * Message for the transport policy, inbox, outbox and identity tests; routed per test through the kernel's
 * "messenger" option (no default route).
 */
final readonly class PolicyMessage
{
    public function __construct(
        public string $id,
        public int $failTimes = 0,
        public bool $dispatchChild = false,
        public int $sleepMs = 0,
        public bool $writeBusinessRow = false,
    ) {
    }
}
