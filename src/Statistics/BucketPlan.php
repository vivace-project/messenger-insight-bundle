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
 * Local, DST-correct buckets of a half-open UTC window and the UTC slot size of the SQL aggregation
 * [tech-decisions/TD-093]: SQL groups in UTC slots, PHP assigns the slots to the local buckets. The slot size divides
 * every bucket boundary: 1 hour for zones with whole-hour offsets in the window, 15 minutes for :30/:45 offsets,
 * 5 minutes for 5-minute buckets. Days have 23 or 25 hours on DST changes; the repeated local hour gives two buckets.
 *
 * @internal
 */
final readonly class BucketPlan
{
    public const array UNITS = ['5min', 'hour', 'day', 'week'];

    /**
     * @param list<array{0: int, 1: int, 2: \DateTimeImmutable}> $buckets [start epoch, end epoch, local start]
     */
    private function __construct(
        public string $unit,
        public array $buckets,
        public int $slotSeconds,
    ) {
    }

    /**
     * @param string $unit one of UNITS or "auto" (the finest unit with at most Series::MAX_BUCKETS buckets)
     */
    public static function for(\DateTimeImmutable $from, \DateTimeImmutable $until, string $unit, \DateTimeZone $zone): self
    {
        if ($until <= $from) {
            $until = $from->modify('+1 second');
        }
        $units = 'auto' === $unit ? self::UNITS : [$unit];
        foreach ($units as $candidate) {
            $buckets = self::buckets($from, $until, $candidate, $zone);
            if (null !== $buckets) {
                return new self($candidate, $buckets, self::slot($candidate, $from, $until, $zone));
            }
        }
        // a fixed unit with too many buckets (e.g. explicit hours over a year) falls back to the coarsest one that fits
        foreach (self::UNITS as $candidate) {
            $buckets = self::buckets($from, $until, $candidate, $zone);
            if (null !== $buckets) {
                return new self($candidate, $buckets, self::slot($candidate, $from, $until, $zone));
            }
        }
        $buckets = self::buckets($from, $until, 'week', $zone, \PHP_INT_MAX) ?? [];

        return new self('week', self::merge($buckets), self::slot('week', $from, $until, $zone));
    }

    /**
     * Index of the bucket containing the UTC epoch second, null outside.
     */
    public function index(int $epoch): ?int
    {
        $low = 0;
        $high = \count($this->buckets) - 1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            [$start, $end] = $this->buckets[$mid];
            if ($epoch < $start) {
                $high = $mid - 1;
            } elseif ($epoch >= $end) {
                $low = $mid + 1;
            } else {
                return $mid;
            }
        }

        return null;
    }

    /**
     * @return list<array{0: int, 1: int, 2: \DateTimeImmutable}>|null null with more than $max buckets
     */
    private static function buckets(\DateTimeImmutable $from, \DateTimeImmutable $until, string $unit, \DateTimeZone $zone, int $max = Series::MAX_BUCKETS): ?array
    {
        $local = $from->setTimezone($zone);
        $start = match ($unit) {
            '5min' => (new \DateTimeImmutable('@'.(intdiv($from->getTimestamp(), 300) * 300)))->setTimezone($zone),
            'hour' => $local->setTime((int) $local->format('G'), 0),
            'day' => $local->setTime(0, 0),
            'week' => $local->setTime(0, 0)->modify('monday this week'),
            default => throw new \InvalidArgumentException('Unknown bucket unit.'),
        };
        $end = $until->getTimestamp();
        $buckets = [];
        while ($start->getTimestamp() < $end) {
            $next = match ($unit) {
                // steps on the UTC timeline: the repeated hour of a DST change stays a bucket of its own (a relative
                // modification of the local time would skip it)
                '5min' => (new \DateTimeImmutable('@'.($start->getTimestamp() + 300)))->setTimezone($zone),
                'hour' => (new \DateTimeImmutable('@'.($start->getTimestamp() + 3600)))->setTimezone($zone),
                'day' => $start->modify('+1 day')->setTime(0, 0),
                default => $start->modify('+7 days')->setTime(0, 0),
            };
            $buckets[] = [$start->getTimestamp(), $next->getTimestamp(), $start];
            if (\count($buckets) > $max) {
                return null;
            }
            $start = $next;
        }

        return $buckets;
    }

    /**
     * @param list<array{0: int, 1: int, 2: \DateTimeImmutable}> $buckets
     *
     * @return list<array{0: int, 1: int, 2: \DateTimeImmutable}>
     */
    private static function merge(array $buckets): array
    {
        $size = max(1, (int) ceil(\count($buckets) / Series::MAX_BUCKETS));
        $merged = [];
        foreach (array_chunk($buckets, $size) as $chunk) {
            $merged[] = [$chunk[0][0], $chunk[\count($chunk) - 1][1], $chunk[0][2]];
        }

        return $merged;
    }

    private static function slot(string $unit, \DateTimeImmutable $from, \DateTimeImmutable $until, \DateTimeZone $zone): int
    {
        if ('5min' === $unit) {
            return 300;
        }
        $offsets = [$zone->getOffset($from)];
        foreach ($zone->getTransitions($from->getTimestamp() - 86400 * 7, $until->getTimestamp()) ?: [] as $transition) {
            $offsets[] = (int) $transition['offset'];
        }
        foreach ([3600, 900, 300] as $slot) {
            if (array_all($offsets, static fn (int $offset): bool => 0 === $offset % $slot)) {
                return $slot;
            }
        }

        return 60;
    }
}
