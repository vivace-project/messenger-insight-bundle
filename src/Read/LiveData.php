<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Statistics\Kpis;
use Vivace\MessengerInsightBundle\Statistics\Series;
use Vivace\MessengerInsightBundle\Statistics\Snapshot;
use Vivace\MessengerInsightBundle\Statistics\SnapshotCache;
use Vivace\MessengerInsightBundle\Statistics\StatisticsSnapshots;
use Vivace\MessengerInsightBundle\Transport\CountResult;
use Vivace\MessengerInsightBundle\Transport\CountState;
use Vivace\MessengerInsightBundle\Transport\QueueInspector;
use Vivace\MessengerInsightBundle\Transport\TransportInfo;
use Vivace\MessengerInsightBundle\Worker\WorkerList;
use Vivace\MessengerInsightBundle\Worker\WorkerRegistry;

/**
 * The live read model of the dashboard, its fragments, the four blocks and the messenger:insight command: every surface
 * reads the same services and shared snapshots. No method authorizes; callers check the rights first.
 *
 * @internal
 */
final class LiveData
{
    public const int LATEST_LIMIT = 10;
    public const int LATEST_TTL = 5;

    public function __construct(
        private readonly StatisticsSnapshots $statistics,
        private readonly SnapshotCache $cache,
        private readonly ExecutionRepository $executions,
        private readonly ?QueueInspector $queues,
        private readonly ?WorkerRegistry $workers,
        private readonly ?ScheduleInspector $schedules,
        private readonly string $timezone,
    ) {
    }

    public function zone(): \DateTimeZone
    {
        return new \DateTimeZone($this->timezone);
    }

    public function last24Hours(): ExecutionFilter
    {
        return new ExecutionFilter(Period::preset('24h', new \DateTimeImmutable(), $this->zone()));
    }

    /**
     * @return Snapshot<Kpis>
     */
    public function kpis(): Snapshot
    {
        return $this->statistics->kpis($this->last24Hours());
    }

    /**
     * @return Snapshot<Series>
     */
    public function throughput(): Snapshot
    {
        return $this->statistics->series($this->last24Hours(), $this->zone(), 'hour');
    }

    /**
     * The latest failed or retrying executions, or the latest executions of every outcome (last seven days).
     *
     * @return Snapshot<list<ExecutionListItem>>
     */
    public function latest(bool $failures): Snapshot
    {
        $filter = new ExecutionFilter(Period::preset('7d', new \DateTimeImmutable(), $this->zone()), $failures ? [Outcome::Failed->value, Outcome::Retrying->value] : []);
        $filter = StatisticsSnapshots::rounded($filter, self::LATEST_TTL);
        $raw = $this->cache->get('latest', [$filter->hash(), $failures], self::LATEST_TTL, fn (): array => array_map(static fn (ExecutionListItem $item): array => $item->toArray(), $this->executions->latest($filter, self::LATEST_LIMIT, $failures)));
        if (null === $raw->value) {
            return Snapshot::empty($raw->state, $raw->computedAt, $raw->computedNow, $raw->reason);
        }
        try {
            $items = array_values(array_map(ExecutionListItem::fromArray(...), $raw->value));
        } catch (\Throwable) {
            return Snapshot::empty(Snapshot::UNAVAILABLE, null, false, 'invalid_snapshot');
        }

        return new Snapshot($raw->state, $items, $raw->computedAt, $raw->computedNow, $raw->reason);
    }

    public function workers(): ?WorkerList
    {
        return $this->workers?->list();
    }

    /**
     * Transports with their native counts. Sums only over transports with the same native count semantics; unknown,
     * unsupported and unreachable counts are listed separately and never counted as 0.
     *
     * Consumers are the workers of the registry that consume a transport; null when the registry cannot be read
     * (unknown, never 0). Without a known complete registry, no observed consumer is no proof of none.
     *
     * @param list<string> $only transport names; empty: every transport
     *
     * @return array{enabled: bool, transports: list<array{info: TransportInfo, count: CountResult, consumers: ?int}>, regular: list<array{semantics: string, sum: int, transports: int}>, failure: list<array{semantics: string, sum: int, transports: int}>, without_count: list<string>, registry_complete: bool}
     */
    public function transports(array $only = []): array
    {
        if (null === $this->queues) {
            return ['enabled' => false, 'transports' => [], 'regular' => [], 'failure' => [], 'without_count' => [], 'registry_complete' => false];
        }
        $consumers = null;
        $complete = false;
        try {
            $list = $this->workers?->list();
            if (null !== $list && 'unavailable' !== $list->state->value) {
                $consumers = [];
                $complete = $list->isKnownComplete();
                foreach ($list->workers as $worker) {
                    foreach ($worker->transports as $name) {
                        $consumers[$name] = ($consumers[$name] ?? 0) + 1;
                    }
                }
            }
        } catch (\Throwable) {
            $consumers = null;
        }
        $rows = [];
        $sums = ['regular' => [], 'failure' => []];
        $without = [];
        foreach ($this->queues->transports() as $info) {
            if ([] !== $only && !\in_array($info->name, $only, true)) {
                continue;
            }
            $count = $this->queues->count($info->name);
            $rows[] = ['info' => $info, 'count' => $count, 'consumers' => null === $consumers ? null : ($consumers[$info->name] ?? 0)];
            if (TransportInfo::CATEGORY_SYNC === $info->category || TransportInfo::CATEGORY_SCHEDULER === $info->category) {
                continue; // listed with the count state "not applicable": no queue to count and no part of a sum
            }
            if (CountState::Ok !== $count->state || null === $count->count || null === $count->semantics) {
                $without[] = $info->name;
                continue;
            }
            $group = $info->isFailureTransport ? 'failure' : 'regular';
            $sums[$group][$count->semantics] ??= ['semantics' => $count->semantics, 'sum' => 0, 'transports' => 0];
            $sums[$group][$count->semantics]['sum'] += $count->count;
            ++$sums[$group][$count->semantics]['transports'];
        }

        return ['enabled' => true, 'transports' => $rows, 'regular' => array_values($sums['regular']), 'failure' => array_values($sums['failure']), 'without_count' => $without, 'registry_complete' => $complete];
    }

    /**
     * The transport names; null when the transport integration is disabled.
     *
     * @return ?list<string>
     */
    public function transportNames(): ?array
    {
        return null === $this->queues ? null : array_values(array_map(static fn (TransportInfo $info): string => $info->name, $this->queues->transports()));
    }

    public function hasSchedules(): bool
    {
        return null !== $this->schedules;
    }

    public function hasTransports(): bool
    {
        return null !== $this->queues;
    }

    public function hasWorkers(): bool
    {
        return null !== $this->workers;
    }
}
