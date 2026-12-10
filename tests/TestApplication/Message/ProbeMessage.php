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
 * Routed to "async": the handler records the Insight context state of the executing process (C7).
 */
final readonly class ProbeMessage
{
    public function __construct(
        public string $id,
        public int $failTimes = 0,
        public bool $nested = false,
        public int $sleepMs = 40,
    ) {
    }
}
