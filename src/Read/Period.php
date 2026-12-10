<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

/**
 * Time windows of lists and statistics: half-open UTC windows [from, until), presets resolved in the application time
 * zone (calendar days, weeks Monday to Sunday and months, DST-correct), and the bucket unit of the statistics chart.
 *
 * Units: "5min", "hour", "day", "week"; "auto" chooses the finest unit with at most 120 buckets.
 */
final readonly class Period
{
    public const array PRESETS = ['1h', '24h', 'today', 'yesterday', '7d', 'last-week', '30d', 'last-month', '90d', 'all'];
    /** 2100-01-01T00:00:00Z: explicit windows lie between 1970 and 2100 */
    public const int MAX_TIMESTAMP = 4102444800;

    public function __construct(
        public string $name,
        public ?\DateTimeImmutable $from,
        public ?\DateTimeImmutable $until,
        public string $unit,
    ) {
    }

    /**
     * @throws InvalidFilter for an unknown preset
     */
    public static function preset(string $name, \DateTimeImmutable $now, \DateTimeZone $zone): self
    {
        $utc = new \DateTimeZone('UTC');
        $local = $now->setTimezone($zone);
        $today = $local->setTime(0, 0);
        $week = $today->modify('monday this week');
        $month = $today->modify('first day of this month');

        // the rolling hour, day and week are actual durations (the bounds of root-tag groups and expensive filters are);
        // modify() would count wall-clock time and add or drop the hour of a daylight saving change
        $back = static fn (int $seconds): \DateTimeImmutable => $now->setTimestamp($now->getTimestamp() - $seconds);

        [$from, $until, $unit] = match ($name) {
            '1h' => [$back(3600), $now, '5min'],
            '24h' => [$back(86400), $now, 'hour'],
            'today' => [$today, $today->modify('+1 day'), 'hour'],
            'yesterday' => [$today->modify('-1 day'), $today, 'hour'],
            '7d' => [$back(7 * 86400), $now, 'day'],
            'last-week' => [$week->modify('-7 days'), $week, 'day'],
            '30d' => [$now->modify('-30 days'), $now, 'day'],
            'last-month' => [$month->modify('-1 month'), $month, 'day'],
            '90d' => [$now->modify('-90 days'), $now, 'week'],
            'all' => [null, null, 'auto'],
            default => throw new InvalidFilter('period', 'unknown_period'),
        };

        return new self($name, $from?->setTimezone($utc), $until?->setTimezone($utc), $unit);
    }

    /**
     * An explicit window; both bounds optional, until after from.
     *
     * @throws InvalidFilter
     */
    public static function custom(?\DateTimeImmutable $from, ?\DateTimeImmutable $until): self
    {
        $utc = new \DateTimeZone('UTC');
        if (null !== $from && null !== $until && $until <= $from) {
            throw new InvalidFilter('until', 'until_not_after_from');
        }
        // a plausible range: no buckets over centuries (memory) and no local mean time offsets before 1970
        foreach (['from' => $from, 'until' => $until] as $field => $time) {
            if (null !== $time && ($time->getTimestamp() < 0 || $time->getTimestamp() > self::MAX_TIMESTAMP)) {
                throw new InvalidFilter($field, 'out_of_range');
            }
        }

        return new self('custom', $from?->setTimezone($utc), $until?->setTimezone($utc), 'auto');
    }
}
