<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

use Doctrine\DBAL\Connection;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Statistics\SnapshotCache;

/**
 * Selection lists of the execution filter: distinct values of the last 24 hours, at most 200 per dimension, shared for
 * five minutes through the coordinated snapshot cache. Suggestions only: every filter value stays free and is validated
 * by the filter itself. One grouped pass over the window instead of one DISTINCT scan per column: measured on 1 million
 * executions, five DISTINCT scans over seven days took about two seconds (columns without an index read the window
 * five times), the grouped pass over 24 hours reads it once through the finished_at index.
 *
 * @internal suggestions of the backend filter
 */
final class FilterOptions
{
    public const int LIMIT = 200;
    public const int TTL = 300;
    public const int HOURS = 24;
    public const array COLUMNS = ['class' => 'message_class', 'transport' => 'transport', 'bus' => 'bus', 'version' => 'application_version', 'schedule' => 'schedule_name'];
    private const string TABLE = 'messenger_execution';

    public function __construct(
        private readonly Connection $connection,
        private readonly SnapshotCache $cache,
    ) {
    }

    /**
     * @return array<string, list<string>> dimension => values (an unavailable list is empty, the filter stays free text)
     */
    public function all(): array
    {
        $snapshot = $this->cache->get('filter_options', [self::HOURS, self::LIMIT], self::TTL, $this->compute(...));
        $result = array_fill_keys(array_keys(self::COLUMNS), []);
        foreach (\is_array($snapshot->value) ? $snapshot->value : [] as $dimension => $values) {
            if (isset($result[$dimension]) && \is_array($values)) {
                $result[$dimension] = array_values(array_filter($values, static fn (mixed $v): bool => \is_string($v) && '' !== $v));
            }
        }

        return $result;
    }

    /**
     * @return array<string, list<string>>
     */
    private function compute(): array
    {
        $since = new \DateTimeImmutable('-'.self::HOURS.' hours');
        $columns = implode(', ', self::COLUMNS);
        $rows = $this->connection->fetchAllNumeric(
            \sprintf('SELECT %1$s FROM %2$s WHERE finished_at >= ? GROUP BY %1$s', $columns, self::TABLE),
            [$since],
            [UtcDateTimeMsType::NAME],
        );
        $sets = array_fill_keys(array_keys(self::COLUMNS), []);
        foreach ($rows as $row) {
            foreach (array_keys(self::COLUMNS) as $i => $dimension) {
                $value = $row[$i] ?? null;
                if (\is_string($value) && '' !== $value) {
                    $sets[$dimension][$value] = true;
                }
            }
        }
        $result = [];
        foreach ($sets as $dimension => $set) {
            $values = array_map(strval(...), array_keys($set));
            sort($values, \SORT_STRING);
            $result[$dimension] = \array_slice($values, 0, self::LIMIT);
        }

        return $result;
    }
}
