<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

/**
 * One interval [start, end) of a time series; start and end in UTC, the local start for the label (the repeated hour of
 * a DST change gives two buckets with different offsets). Counts per outcome, including skipped.
 */
final readonly class Bucket
{
    /**
     * @param array<string, int> $counts outcome => executions
     */
    public function __construct(
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public \DateTimeImmutable $localStart,
        public array $counts,
    ) {
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    /** Processing attempts without skips (the throughput of the bucket). */
    public function attempts(): int
    {
        return $this->total() - ($this->counts['skipped'] ?? 0);
    }
}
