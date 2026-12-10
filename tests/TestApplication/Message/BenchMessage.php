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
 * Benchmark message (routed to the in-memory "bench" transport). The payload is representative (~2 KiB).
 */
final readonly class BenchMessage
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public int $sequence,
        public array $payload = [],
        public bool $fail = false,
        public int $resultBytes = 0,
        public bool $nested = false,
    ) {
    }
}
