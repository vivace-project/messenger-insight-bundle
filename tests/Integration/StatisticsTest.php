<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Statistics\Bucket;
use Vivace\MessengerInsightBundle\Statistics\GroupTable;
use Vivace\MessengerInsightBundle\Statistics\StatisticsProvider;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * Statistics from the journal with the list's filter definition: the defined key figures and rates (unknown with a
 * denominator of 0), averages without NULL values and without skips with sample counts, overlapping root-tag groups
 * with separate totals, local DST-correct buckets (23/25-hour days, the repeated hour) and zones with :30/:45 offsets.
 *
 * Proves [test-plan/TM-66, TM-73]
 */
final class StatisticsTest extends InsightTestCase
{
    use JournalRows;

    public function testKeyFiguresRatesAndMeasurements(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $at = new \DateTimeImmutable('2026-12-03 10:00:00', new \DateTimeZone('UTC'));
        // the example of the concept: H=2, F=1, R=4, S=0
        foreach ([[Outcome::Handled, 100], [Outcome::Handled, null], [Outcome::Failed, 300], [Outcome::Retrying, 50], [Outcome::Retrying, 50], [Outcome::Retrying, null], [Outcome::Retrying, 10]] as [$outcome, $run]) {
            $this->record(finishedAt: $at, outcome: $outcome, runMs: $run, waitMs: 5);
        }
        $kpis = $this->provider()->kpis($this->filter(), $at->modify('+50 minutes'));
        self::assertSame([2, 1, 4, 0, 7, 7], [$kpis->handled, $kpis->failed, $kpis->retrying, $kpis->skipped, $kpis->attempts(), $kpis->executions()]);
        self::assertSame([1 / 3, 5 / 7, 4 / 7, 2 / 7], [$kpis->completionFailureRate(), $kpis->attemptFailureRate(), $kpis->retryRate(), $kpis->attemptSuccessRate()]);
        self::assertSame([102.0, 300, 5], [$kpis->run->average, $kpis->run->maximum, $kpis->run->samples], 'NULL run times excluded, sample count 5');
        self::assertNull($kpis->queueLatency->average, 'no value at all: unknown, not 0');
        self::assertSame(0, $kpis->queueLatency->samples);

        // a skip with measurements counts separately and never enters attempts, rates or times
        $this->record(finishedAt: $at, outcome: Outcome::Skipped, attempt: null, runMs: 99999, skipReason: 'inbox_duplicate');
        $with = $this->provider()->kpis($this->filter(), new \DateTimeImmutable('2026-12-03 12:00:00', new \DateTimeZone('UTC')));
        self::assertSame([1, 7, 8, 300], [$with->skipped, $with->attempts(), $with->executions(), $with->run->maximum]);
        self::assertSame($kpis->attemptFailureRate(), $with->attemptFailureRate());
        self::assertEqualsWithDelta(7 / (24 * 60), $with->throughputPerMinute, 1e-9, 'attempts per minute over the window');

        $empty = $this->provider()->kpis($this->filter(['outcome' => ['handled'], 'class' => ['App\\None']]), $at);
        self::assertSame([null, null, null, null], [$empty->completionFailureRate(), $empty->attemptFailureRate(), $empty->retryRate(), $empty->run->average], 'denominator 0: unknown');
    }

    public function testRootTagGroupsOverlapAndTotalsAreSeparate(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $at = new \DateTimeImmutable('2026-12-03 10:00:00', new \DateTimeZone('UTC'));
        $this->record(finishedAt: $at, tags: ['billing:invoice', 'billing:refund', 'export']);
        $this->record(finishedAt: $at, tags: ['billing'], outcome: Outcome::Failed);
        $this->record(finishedAt: $at);
        $table = $this->provider()->groups($this->filter(), GroupTable::ROOT_TAG, 100, $at);
        $rows = [];
        foreach ($table->rows as $row) {
            $rows[$row->key] = [$row->kpis->handled, $row->kpis->failed];
        }
        self::assertSame(['billing' => [1, 1], '' => [1, 0], 'export' => [1, 0]], $rows, 'once per root although two billing tags; untagged group');
        self::assertTrue($table->overlapping);
        self::assertSame([2, 1], [$table->totals->handled, $table->totals->failed], 'totals are no sum of overlapping groups');

        $transports = $this->provider()->groups($this->filter(), GroupTable::TRANSPORT, 100, $at);
        self::assertSame(['async'], array_map(static fn ($r): string => $r->key, $transports->rows));

        // root-tag groups only for windows of at most 24 hours of actual duration, also across a daylight saving change
        self::assertTrue($this->rootTagAllowed(['period' => '24h']));
        self::assertTrue($this->rootTagAllowed(['from' => '2026-03-29T00:00', 'until' => '2026-03-30T00:00']), 'the local day of the change to summer time has 23 hours');
        self::assertFalse($this->rootTagAllowed(['from' => '2026-10-25T00:00', 'until' => '2026-10-26T00:00']), 'the local day of the change to winter time has 25 hours: no silent 24 hours');
        self::assertFalse($this->rootTagAllowed(['period' => '7d']), 'seven days');
        self::assertFalse($this->rootTagAllowed(['period' => 'all']), 'an open window');
        $this->expectException(InvalidFilter::class);
        $this->provider()->groups($this->filter(['period' => '7d']), GroupTable::ROOT_TAG, 100, $at);
    }

    public function testDaylightSavingBucketsInZurich(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $zone = new \DateTimeZone('Europe/Zurich');
        // 29.03.2026: 23 hours; 25.10.2026: 25 hours with the repeated hour 02:00
        $spring = $this->provider()->series($this->filter(['from' => '2026-03-29T00:00:00+01:00', 'until' => '2026-03-30T00:00:00+02:00'], $zone), $zone, 'hour');
        self::assertCount(23, $spring->buckets);
        $this->record(finishedAt: new \DateTimeImmutable('2026-10-25 00:30:00', new \DateTimeZone('UTC'))); // 02:30+02:00
        $this->record(finishedAt: new \DateTimeImmutable('2026-10-25 01:30:00', new \DateTimeZone('UTC'))); // 02:30+01:00
        $autumn = $this->provider()->series($this->filter(['from' => '2026-10-25T00:00:00+02:00', 'until' => '2026-10-26T00:00:00+01:00'], $zone), $zone, 'hour');
        self::assertCount(25, $autumn->buckets);
        $labels = array_map(static fn (Bucket $b): string => $b->localStart->format('H:i P'), $autumn->buckets);
        self::assertSame(['02:00 +02:00', '02:00 +01:00'], [$labels[2], $labels[3]], 'the repeated hour gives two buckets');
        self::assertSame([1, 1], [$autumn->buckets[2]->total(), $autumn->buckets[3]->total()]);
        $days = $this->provider()->series($this->filter(['from' => '2026-10-24T00:00:00+02:00', 'until' => '2026-10-27T00:00:00+01:00'], $zone), $zone, 'day');
        self::assertSame([24, 25, 24], array_map(static fn (Bucket $b): int => intdiv($b->end->getTimestamp() - $b->start->getTimestamp(), 3600), $days->buckets));
        self::assertSame(2, $days->buckets[1]->total());
    }

    public function testHalfAndQuarterHourOffsetsAndTheBucketLimit(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        // 23:50 UTC on 2 Dec is 05:20 (+05:30) and 05:35 (+05:45) on 3 Dec; 18:20 UTC is 23:50 / 00:05 local
        $this->record(finishedAt: new \DateTimeImmutable('2026-12-02 18:20:00', new \DateTimeZone('UTC')));
        foreach (['Asia/Kolkata' => [1, 0], 'Asia/Kathmandu' => [0, 1]] as $name => $expected) {
            $zone = new \DateTimeZone($name);
            $series = $this->provider()->series($this->filter(['from' => '2026-12-02T00:00:00', 'until' => '2026-12-04T00:00:00'], $zone), $zone, 'day');
            self::assertSame($expected, [$series->buckets[0]->total(), $series->buckets[1]->total()], $name.': assigned to the local day');
            self::assertSame('00:00', $series->buckets[1]->localStart->format('H:i'));
        }
        $year = $this->provider()->series($this->filter(['from' => '2025-12-01T00:00:00+00:00', 'until' => '2026-12-01T00:00:00+00:00']), new \DateTimeZone('UTC'));
        self::assertLessThanOrEqual(120, \count($year->buckets), 'at most 120 buckets');
        self::assertSame('week', $year->unit);
    }

    /**
     * @param array<string, string> $query
     */
    private function rootTagAllowed(array $query): bool
    {
        $zurich = new \DateTimeZone('Europe/Zurich');

        return StatisticsProvider::rootTagWindowAllowed(ExecutionFilter::fromQuery($query, new \DateTimeImmutable('2026-11-05 12:00:00', $zurich), $zurich), new \DateTimeImmutable('2026-11-05 11:00:00', new \DateTimeZone('UTC')));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function filter(array $query = [], ?\DateTimeZone $zone = null): ExecutionFilter
    {
        $now = new \DateTimeImmutable('2026-12-03 12:00:00', new \DateTimeZone('UTC'));

        return ExecutionFilter::fromQuery($query + (isset($query['from']) ? [] : ['period' => '24h']), $now, $zone ?? new \DateTimeZone('UTC'));
    }

    private function provider(): StatisticsProvider
    {
        $provider = $this->service('mi_test.statistics.provider');
        \assert($provider instanceof StatisticsProvider);

        return $provider;
    }
}
