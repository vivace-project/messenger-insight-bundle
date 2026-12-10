<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\Period;

/**
 * The statistics of the dashboard, the blocks and the statistics page through the shared snapshot cache with the
 * agreed TTLs (KPIs 15 s, throughput 60 s, statistics 30 s) and coordinated recomputation [tech-decisions/TD-095].
 * Relative windows are part of the key by name, so their snapshot follows the cache interval.
 */
final class StatisticsSnapshots
{
    public const int KPI_TTL = 15;
    public const int THROUGHPUT_TTL = 60;
    public const int STATISTICS_TTL = 30;

    public function __construct(
        private readonly StatisticsProvider $provider,
        private readonly SnapshotCache $cache,
    ) {
    }

    /**
     * @return Snapshot<Kpis>
     */
    public function kpis(ExecutionFilter $filter, int $ttl = self::KPI_TTL): Snapshot
    {
        $filter = self::rounded($filter, $ttl);

        return self::map($this->cache->get('kpis', [$filter->hash()], $ttl, fn (): array => $this->provider->kpis($filter)->toArray()), Kpis::fromArray(...));
    }

    /**
     * @return Snapshot<Series>
     */
    public function series(ExecutionFilter $filter, \DateTimeZone $zone, ?string $unit = null, int $ttl = self::THROUGHPUT_TTL): Snapshot
    {
        $filter = self::rounded($filter, $ttl);

        return self::map($this->cache->get('series', [$filter->hash(), $zone->getName(), $unit], $ttl, fn (): array => $this->provider->series($filter, $zone, $unit)->toArray()), Series::fromArray(...));
    }

    /**
     * @return Snapshot<GroupTable>
     */
    public function groups(ExecutionFilter $filter, string $dimension, int $limit = StatisticsProvider::DEFAULT_GROUP_LIMIT, int $ttl = self::STATISTICS_TTL): Snapshot
    {
        $filter = self::rounded($filter, $ttl);

        return self::map($this->cache->get('groups', [$filter->hash(), $dimension, $limit], $ttl, fn (): array => $this->provider->groups($filter, $dimension, $limit)->toArray()), GroupTable::fromArray(...));
    }

    /**
     * A relative window (last hour, last 24 hours, ...) ends on the next multiple of the cache interval, so that
     * requests within one interval share one snapshot key; calendar and explicit windows stay unchanged.
     */
    public static function rounded(ExecutionFilter $filter, int $ttl): ExecutionFilter
    {
        $period = $filter->period;
        if (!\in_array($period->name, ['1h', '24h', '7d', '30d', '90d'], true) || null === $period->from || null === $period->until || $ttl < 1) {
            return $filter;
        }
        $until = (int) $period->until->format('U');
        $duration = $until - (int) $period->from->format('U');
        $end = (int) (ceil($until / $ttl) * $ttl);
        $utc = new \DateTimeZone('UTC');

        return $filter->withPeriod(new Period($period->name, new \DateTimeImmutable('@'.($end - $duration))->setTimezone($utc), new \DateTimeImmutable('@'.$end)->setTimezone($utc), $period->unit));
    }

    /**
     * @template T
     *
     * @param Snapshot<array<array-key, mixed>> $snapshot
     * @param \Closure(mixed): T                $from
     *
     * @return Snapshot<T>
     */
    private static function map(Snapshot $snapshot, \Closure $from): Snapshot
    {
        if (null === $snapshot->value) {
            return Snapshot::empty($snapshot->state, $snapshot->computedAt, $snapshot->computedNow, $snapshot->reason);
        }
        try {
            return new Snapshot($snapshot->state, $from($snapshot->value), $snapshot->computedAt, $snapshot->computedNow, $snapshot->reason);
        } catch (\Throwable) {
            return Snapshot::empty(Snapshot::UNAVAILABLE, null, false, 'invalid_snapshot');
        }
    }
}
