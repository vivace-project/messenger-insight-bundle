<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Read\ExecutionCriteria;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;

/**
 * Public statistics service [tech-decisions/TD-093]: key figures, the time series and groupings from the execution
 * journal with the same filter definition as the list. SQL aggregates in UTC (counts, sums, sample counts and maxima
 * of the valid values); PHP derives rates (unknown with a denominator of 0), averages and the local buckets. Skipped
 * executions are counted separately and never enter attempts, rates or time measurements.
 *
 * Platforms: MySQL and MariaDB (TIMESTAMPDIFF for UTC slots, JSON_TABLE for root tags) and SQLite for tests (json_each).
 */
final class StatisticsProvider
{
    public const int DEFAULT_GROUP_LIMIT = 100;

    /**
     * Root-tag groups evaluate the tags of every row of the window (JSON_TABLE); they are offered for windows of at most
     * 24 hours of actual duration, the same on MySQL and MariaDB. A longer or open window is refused, never shortened; a
     * local calendar day across a daylight saving change (25 hours) is longer. Measured on 1 million executions: seven
     * days exceeded the journal read budget on MariaDB.
     */
    public const int ROOT_TAG_MAX_SECONDS = 86400;
    private const string TABLE = 'messenger_execution';
    private const string METRICS = 'COUNT(*) AS n, SUM(wait_ms) AS sw, COUNT(wait_ms) AS cw, MAX(wait_ms) AS mw, SUM(queue_latency_ms) AS sq, COUNT(queue_latency_ms) AS cq, MAX(queue_latency_ms) AS mq, SUM(run_ms) AS sr, COUNT(run_ms) AS cr, MAX(run_ms) AS mr, SUM(memory_peak) AS sm, COUNT(memory_peak) AS cm, MAX(memory_peak) AS mm';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function kpis(ExecutionFilter $filter, ?\DateTimeImmutable $now = null): Kpis
    {
        $criteria = ExecutionCriteria::of($filter);
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT outcome, %s FROM %s WHERE %s GROUP BY outcome', self::METRICS, self::TABLE, $criteria->sql()),
            $criteria->params,
            $criteria->types,
        );

        return self::summarize($rows, $this->minutes($filter, $criteria, $now));
    }

    /**
     * The time series of the filter's window in the given zone, at most 120 buckets; empty buckets included.
     */
    public function series(ExecutionFilter $filter, \DateTimeZone $zone, ?string $unit = null, ?\DateTimeImmutable $now = null): Series
    {
        $criteria = ExecutionCriteria::of($filter);
        [$from, $until] = $this->window($filter, $criteria, $now);
        $plan = BucketPlan::for($from, $until, $unit ?? $filter->period->unit, $zone);
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT %1$s AS slot, outcome, COUNT(*) AS n FROM %2$s WHERE %3$s GROUP BY %1$s, outcome', $this->slotExpression($plan->slotSeconds, ''), self::TABLE, $criteria->sql()),
            $criteria->params,
            $criteria->types,
        );
        $counts = array_fill(0, \count($plan->buckets), []);
        foreach ($rows as $row) {
            $index = $plan->index(self::int($row['slot'] ?? 0) * $plan->slotSeconds);
            if (null === $index) {
                continue;
            }
            $outcome = self::string($row['outcome'] ?? '');
            $counts[$index][$outcome] = ($counts[$index][$outcome] ?? 0) + self::int($row['n'] ?? 0);
        }
        $utc = new \DateTimeZone('UTC');
        $buckets = [];
        foreach ($plan->buckets as $i => [$start, $end, $local]) {
            $buckets[] = new Bucket((new \DateTimeImmutable('@'.$start))->setTimezone($utc), (new \DateTimeImmutable('@'.$end))->setTimezone($utc), $local, $counts[$i]);
        }

        return new Series($plan->unit, $zone->getName(), $buckets);
    }

    /**
     * Groups of one dimension (class, transport, root tag, execution mode, deployment version) with separately
     * computed totals.
     */
    public function groups(ExecutionFilter $filter, string $dimension, int $limit = self::DEFAULT_GROUP_LIMIT, ?\DateTimeImmutable $now = null): GroupTable
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidFilter('limit', 'out_of_range');
        }
        if (GroupTable::ROOT_TAG === $dimension && !self::rootTagWindowAllowed($filter, $now)) {
            throw new InvalidFilter('period', 'root_tag_window');
        }
        $criteria = ExecutionCriteria::of($filter);
        $minutes = $this->minutes($filter, $criteria, $now);
        if (GroupTable::ROOT_TAG === $dimension) {
            $rows = $this->rootTagRows($filter);
        } else {
            $column = match ($dimension) {
                GroupTable::CLASS_ => 'message_class',
                GroupTable::TRANSPORT => 'transport',
                GroupTable::MODE => 'execution_mode',
                GroupTable::VERSION => 'application_version',
                default => throw new InvalidFilter('group', 'unknown_dimension'),
            };
            $rows = $this->connection->fetchAllAssociative(
                \sprintf('SELECT %1$s AS g, outcome, %2$s FROM %3$s WHERE %4$s GROUP BY %1$s, outcome', $column, self::METRICS, self::TABLE, $criteria->sql()),
                $criteria->params,
                $criteria->types,
            );
        }
        $byGroup = [];
        foreach ($rows as $row) {
            $byGroup[self::string($row['g'] ?? '')][] = $row;
        }
        $groups = [];
        foreach ($byGroup as $key => $groupRows) {
            $groups[] = new GroupRow((string) $key, self::summarize($groupRows, $minutes));
        }
        usort($groups, static fn (GroupRow $a, GroupRow $b): int => [$b->kpis->attempts(), $b->kpis->executions(), $a->key] <=> [$a->kpis->attempts(), $a->kpis->executions(), $b->key]);

        return new GroupTable($dimension, \array_slice($groups, 0, $limit), $this->kpis($filter, $now), \count($groups) > $limit, GroupTable::ROOT_TAG === $dimension);
    }

    /**
     * One row per (execution, root tag): an execution counts at most once per root, but in every root it has; the
     * group "" holds the executions without tags.
     *
     * @return list<array<string, mixed>>
     */
    private function rootTagRows(ExecutionFilter $filter): array
    {
        $criteria = ExecutionCriteria::of($filter, 'e.');
        $platform = $this->connection->getDatabasePlatform();
        // one pass: the left join yields one row without a tag for an execution without tags (the group ""), so the
        // untagged executions need no second scan of the window
        if ($platform instanceof AbstractMySQLPlatform) {
            $from = 'messenger_execution e LEFT JOIN JSON_TABLE(e.tags, \'$[*]\' COLUMNS (tag VARCHAR(255) PATH \'$\')) jt ON 1 = 1';
            $root = "SUBSTRING_INDEX(jt.tag, ':', 1)";
        } elseif ($platform instanceof SQLitePlatform) {
            $from = 'messenger_execution e LEFT JOIN json_each(e.tags) jt ON 1 = 1';
            $root = "CASE WHEN instr(jt.value, ':') > 0 THEN substr(jt.value, 1, instr(jt.value, ':') - 1) ELSE jt.value END";
        } else {
            throw new \LogicException('Unsupported database platform for root tag statistics.');
        }
        $metrics = str_replace(['(wait_ms)', '(queue_latency_ms)', '(run_ms)', '(memory_peak)'], ['(x.wait_ms)', '(x.queue_latency_ms)', '(x.run_ms)', '(x.memory_peak)'], self::METRICS);

        return $this->connection->fetchAllAssociative(
            \sprintf("SELECT x.g, x.outcome, %s FROM (SELECT DISTINCT e.id, COALESCE(%s, '') AS g, e.outcome, e.wait_ms, e.queue_latency_ms, e.run_ms, e.memory_peak FROM %s WHERE %s) x GROUP BY x.g, x.outcome", $metrics, $root, $from, $criteria->sql()),
            $criteria->params,
            $criteria->types,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows one row per outcome with the METRICS columns
     */
    private static function summarize(array $rows, ?float $minutes): Kpis
    {
        $count = ['handled' => 0, 'failed' => 0, 'retrying' => 0, 'skipped' => 0];
        $metrics = ['w' => [0, 0, null], 'q' => [0, 0, null], 'r' => [0, 0, null], 'm' => [0, 0, null]];
        foreach ($rows as $row) {
            $outcome = self::string($row['outcome'] ?? '');
            if (!isset($count[$outcome])) {
                continue;
            }
            $count[$outcome] += self::int($row['n'] ?? 0);
            if ('skipped' === $outcome) {
                continue; // a skip with measurements never enters the time statistics
            }
            foreach (array_keys($metrics) as $m) {
                $metrics[$m][0] += self::int($row['s'.$m] ?? 0);
                $metrics[$m][1] += self::int($row['c'.$m] ?? 0);
                $max = $row['m'.$m] ?? null;
                if (is_numeric($max)) {
                    $metrics[$m][2] = max($metrics[$m][2] ?? (int) $max, (int) $max);
                }
            }
        }
        $attempts = $count['handled'] + $count['failed'] + $count['retrying'];

        return new Kpis(
            $count['handled'],
            $count['failed'],
            $count['retrying'],
            $count['skipped'],
            null === $minutes || $minutes <= 0 ? null : $attempts / $minutes,
            Measure::of(...$metrics['w']),
            Measure::of(...$metrics['q']),
            Measure::of(...$metrics['r']),
            Measure::of(...$metrics['m']),
        );
    }

    /**
     * Whether root-tag groups may be computed for the window of the filter: a known start and at most
     * ROOT_TAG_MAX_SECONDS of actual duration; an open window is not allowed.
     */
    public static function rootTagWindowAllowed(ExecutionFilter $filter, ?\DateTimeImmutable $now = null): bool
    {
        $from = $filter->period->from;
        if (null === $from) {
            return false;
        }
        $until = $filter->period->until ?? $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $until->getTimestamp() - $from->getTimestamp() <= self::ROOT_TAG_MAX_SECONDS;
    }

    /**
     * The effective window: the filter's bounds, until defaults to now, an open start to the oldest matching row.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function window(ExecutionFilter $filter, ExecutionCriteria $criteria, ?\DateTimeImmutable $now): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        // a calendar window ending in the future keeps its buckets (no data there yet)
        $until = $filter->period->until ?? $now;
        $from = $filter->period->from;
        if (null === $from) {
            $oldest = $this->connection->fetchOne(\sprintf('SELECT MIN(finished_at) FROM %s WHERE %s', self::TABLE, $criteria->sql()), $criteria->params, $criteria->types);
            $date = null === $oldest || false === $oldest ? null : $this->connection->convertToPHPValue($oldest, UtcDateTimeMsType::NAME);
            $from = $date instanceof \DateTimeImmutable ? $date : $until->modify('-1 hour');
        }

        return [$from, $until];
    }

    private function minutes(ExecutionFilter $filter, ExecutionCriteria $criteria, ?\DateTimeImmutable $now): ?float
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        [$from, $until] = $this->window($filter, $criteria, $now);
        $end = min($until, $now); // the throughput of a calendar window that has not ended counts the elapsed part

        return $end > $from ? ($end->getTimestamp() - $from->getTimestamp()) / 60 : null;
    }

    private function slotExpression(int $seconds, string $alias): string
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            // arithmetic on the stored UTC value, independent of the session time zone
            return \sprintf("FLOOR(TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', %sfinished_at) / %d)", $alias, $seconds);
        }
        if ($platform instanceof SQLitePlatform) {
            return \sprintf("(CAST(strftime('%%s', %sfinished_at) AS INTEGER) / %d)", $alias, $seconds);
        }

        throw new \LogicException('Unsupported database platform for statistics.');
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
