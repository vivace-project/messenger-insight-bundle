<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

/**
 * Observed start of the last relevant send operation into the business target transport, Unix milliseconds
 *. Not broker-confirmed.
 */
final readonly class EnqueueStamp implements InsightStampInterface
{
    public function __construct(
        public int $queuedAtMs,
    ) {
    }

    public function isValid(): bool
    {
        return null !== StampValues::unixMs($this->queuedAtMs);
    }

    /**
     * @return array{v: int, queued_at_ms: int}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'queued_at_ms' => $this->queuedAtMs];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->queuedAtMs = StampValues::unixMs($data['queued_at_ms'] ?? null) ?? 0;
    }
}
