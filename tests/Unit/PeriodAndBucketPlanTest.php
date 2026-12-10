<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Read\Period;
use Vivace\MessengerInsightBundle\Statistics\BucketPlan;
use Vivace\MessengerInsightBundle\Statistics\Series;

/**
 * Calendar windows of the shared filter in the backend time zone (today, yesterday, last week from Monday, last month
 * from the first day, rolling windows) and the bucket plan of long or explicit windows: a fixed unit with too many
 * buckets falls back to a coarser one, beyond the coarsest unit the weeks are merged to at most the bucket limit,
 * without gaps between the buckets.
 *
 * Proves [test-plan/TM-65, TM-66]
 */
final class PeriodAndBucketPlanTest extends TestCase
{
    public function testCalendarAndRollingWindowsInTheBackendTimeZone(): void
    {
        $zone = new \DateTimeZone('Europe/Zurich');
        $now = new \DateTimeImmutable('2026-12-03 10:15:00', $zone); // a Thursday
        $utc = static fn (?\DateTimeImmutable $t): ?string => $t?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $expected = [
            'today' => ['2026-12-02 23:00:00', '2026-12-03 23:00:00', 'hour'],
            'yesterday' => ['2026-12-01 23:00:00', '2026-12-02 23:00:00', 'hour'],
            'last-week' => ['2026-11-22 23:00:00', '2026-11-29 23:00:00', 'day'],
            'last-month' => ['2026-10-31 23:00:00', '2026-11-30 23:00:00', 'day'],
            '30d' => ['2026-11-03 09:15:00', '2026-12-03 09:15:00', 'day'],
            '90d' => ['2026-09-04 08:15:00', '2026-12-03 09:15:00', 'week'],
            '1h' => ['2026-12-03 08:15:00', '2026-12-03 09:15:00', '5min'],
        ];
        foreach ($expected as $name => [$from, $until, $unit]) {
            $period = Period::preset($name, $now, $zone);
            self::assertSame([$from, $until, $unit], [$utc($period->from), $utc($period->until), $period->unit], $name);
        }
        $all = Period::preset('all', $now, $zone);
        self::assertNull($all->from);
        self::assertNull($all->until);
        $this->expectException(InvalidFilter::class);
        Period::preset('century', $now, $zone);
    }

    public function testTheDefaultSevenDayPeriodKeepsTheExpensiveFiltersAcrossTheChangeToWinterTime(): void
    {
        // with a default time zone that has summer time, the rolling week and day stay actual durations across a change
        // of the clocks (168 and 24 hours), so the expensive filters and root-tag groups accept the default periods
        $default = date_default_timezone_get();
        date_default_timezone_set('Europe/Zurich');
        try {
            $zone = new \DateTimeZone('Europe/Zurich');
            foreach (['2026-10-27 12:00:00', '2026-03-31 12:00:00', '2026-12-03 10:15:00'] as $moment) {
                $filter = ExecutionFilter::fromQuery(['tag' => 'billing'], new \DateTimeImmutable($moment), $zone);
                self::assertSame('7d', $filter->period->name, $moment);
            }
            // the rolling day is 24 hours of actual duration on the day of the change as well (root-tag groups)
            $day = Period::preset('24h', new \DateTimeImmutable('2026-10-25 12:00:00'), $zone);
            self::assertSame(86400, ($day->until?->getTimestamp() ?? 0) - ($day->from?->getTimestamp() ?? 0));
            $this->expectException(InvalidFilter::class);
            ExecutionFilter::fromQuery(['tag' => 'billing', 'period' => '30d'], new \DateTimeImmutable('2026-10-27 12:00:00'), $zone);
        } finally {
            date_default_timezone_set($default);
        }
    }

    public function testLongAndExplicitWindowsStayWithinTheBucketLimitWithoutGaps(): void
    {
        $zone = new \DateTimeZone('Europe/Zurich');
        $from = new \DateTimeImmutable('2026-11-01 00:00:00', $zone);

        $hours = BucketPlan::for($from, $from->modify('+30 days'), 'hour', $zone);
        self::assertSame('day', $hours->unit, 'explicit hours over 30 days fall back to the next unit that fits');
        self::assertCount(30, $hours->buckets);

        $years = BucketPlan::for($from, $from->modify('+5 years'), 'auto', $zone);
        self::assertSame('week', $years->unit);
        self::assertLessThanOrEqual(Series::MAX_BUCKETS, \count($years->buckets), 'weeks beyond the limit are merged');
        $weeks = (int) ceil(($from->modify('+5 years')->getTimestamp() - $from->getTimestamp()) / 604800);
        self::assertGreaterThanOrEqual(intdiv($weeks, (int) ceil($weeks / Series::MAX_BUCKETS)), \count($years->buckets), 'merged in equal chunks of whole weeks');
        foreach ($years->buckets as $i => $bucket) {
            if ($i > 0) {
                self::assertSame($years->buckets[$i - 1][1], $bucket[0], 'no gap and no overlap between merged buckets');
            }
        }
        $first = $years->buckets[0][0];
        $last = $years->buckets[\count($years->buckets) - 1][1];
        self::assertLessThanOrEqual($from->getTimestamp(), $first, 'the window is covered from its start');
        self::assertGreaterThanOrEqual($from->modify('+5 years')->getTimestamp(), $last, 'to its end');
        self::assertSame(0, $years->index($from->getTimestamp() + 3600));
        self::assertNull($years->index($first - 1), 'outside the plan');

        $empty = BucketPlan::for($from, $from, 'auto', $zone);
        self::assertNotEmpty($empty->buckets, 'an empty window becomes one second, never an error');
    }
}
