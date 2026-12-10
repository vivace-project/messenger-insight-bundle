<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

/**
 * Raw journal rows with all journal columns and a multi-row DBAL insert, for tests that need many rows. UUID columns are written binary (Symfony "uuid" type on
 * MySQL/MariaDB = BINARY(16), SQLite = BLOB); timestamps as 'Y-m-d H:i:s.v' (DATETIME(3)).
 */
final class ExecutionRows
{
    public const array COLUMNS = ['execution_id', 'trace_id', 'attempt', 'message_id', 'correlation_id', 'causation_id', 'worker_id', 'worker', 'message_class', 'label', 'tags', 'tag_path', 'bus', 'transport', 'execution_mode', 'outcome', 'skip_reason', 'dispatched_at', 'queued_at', 'available_at', 'received_at', 'started_at', 'finished_at', 'wait_ms', 'queue_latency_ms', 'run_ms', 'memory_peak', 'error_class', 'error_message', 'error_details', 'redelivery_count', 'handlers', 'payload', 'application_version', 'schedule_run_id', 'schedule_name', 'schedule_task_id', 'schedule_triggered_at', 'schedule_manual'];

    private const array BINARY = ['execution_id' => true, 'trace_id' => true, 'worker_id' => true, 'schedule_run_id' => true];

    /**
     * @param array<string, mixed> $overrides values in PHP form (UUID strings, DateTimeImmutable, arrays for JSON)
     *
     * @return array<string, mixed> row in database form
     */
    public static function row(array $overrides = []): array
    {
        $finished = $overrides['finished_at'] ?? new \DateTimeImmutable('2026-11-30 10:00:00', new \DateTimeZone('UTC'));
        $tags = $overrides['tags'] ?? [];
        $outcome = $overrides['outcome'] ?? 'handled';
        $php = $overrides + [
            'execution_id' => Uuid::v7()->toRfc4122(),
            'trace_id' => Uuid::v7()->toRfc4122(),
            'attempt' => 'skipped' === $outcome ? null : 1,
            'message_id' => null, 'correlation_id' => null, 'causation_id' => null, 'worker_id' => null, 'worker' => null,
            'message_class' => 'App\\Message\\M08Probe', 'label' => null, 'bus' => 'messenger.bus.default',
            'transport' => 'async', 'execution_mode' => 'async', 'outcome' => $outcome,
            'skip_reason' => 'skipped' === $outcome ? 'inbox_duplicate' : null,
            'dispatched_at' => null, 'queued_at' => null, 'available_at' => null, 'received_at' => null, 'started_at' => null,
            'finished_at' => $finished, 'wait_ms' => null, 'queue_latency_ms' => null,
            'run_ms' => 'skipped' === $outcome ? null : 10, 'memory_peak' => 'skipped' === $outcome ? null : 33554432,
            'error_class' => null, 'error_message' => null, 'error_details' => null, 'redelivery_count' => null,
            'handlers' => [], 'payload' => null, 'application_version' => null,
            'schedule_run_id' => null, 'schedule_name' => null, 'schedule_task_id' => null, 'schedule_triggered_at' => null,
            'schedule_manual' => false,
        ];
        $php['tags'] = $tags;
        $php['tag_path'] = $overrides['tag_path'] ?? self::tagPath(\is_array($tags) ? array_values(array_filter($tags, \is_string(...))) : []);

        return self::toDatabase($php);
    }

    /**
     * Deduplicated hierarchical prefixes in delimiter form: ['billing:invoice', 'crm'] →
     * "|billing|billing:invoice|crm|"; no tags → "".
     *
     * @param list<string> $tags
     */
    public static function tagPath(array $tags): string
    {
        $prefixes = [];
        foreach ($tags as $tag) {
            $parts = explode(':', $tag);
            for ($i = 1, $n = \count($parts); $i <= $n; ++$i) {
                $prefixes[implode(':', \array_slice($parts, 0, $i))] = true;
            }
        }
        if ([] === $prefixes) {
            return '';
        }
        $keys = array_keys($prefixes);
        sort($keys, \SORT_STRING);

        return '|'.implode('|', $keys).'|';
    }

    /**
     * @param array<string, mixed> $php
     *
     * @return array<string, mixed>
     */
    public static function toDatabase(array $php): array
    {
        $row = [];
        foreach (self::COLUMNS as $c) {
            $v = $php[$c] ?? null;
            if (isset(self::BINARY[$c]) && null !== $v) {
                $v = \is_string($v) && 16 === \strlen($v) ? $v : Uuid::fromString(\is_string($v) ? $v : '')->toBinary();
            } elseif ($v instanceof \DateTimeInterface) {
                $v = \DateTimeImmutable::createFromInterface($v)->setTimezone(new \DateTimeZone('UTC'))->format('schedule_triggered_at' === $c ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.v');
            } elseif (\is_array($v)) {
                $v = json_encode($v, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
            } elseif (\is_bool($v)) {
                $v = $v ? 1 : 0;
            }
            $row[$c] = $v;
        }

        return $row;
    }

    /**
     * Multi-row INSERT (one statement per call).
     *
     * @param list<array<string, mixed>> $rows database form
     */
    public static function insert(Connection $connection, array $rows, string $table = 'messenger_execution'): int
    {
        if ([] === $rows) {
            return 0;
        }
        $one = '('.implode(',', array_fill(0, \count(self::COLUMNS), '?')).')';
        $sql = 'INSERT INTO '.$table.' ('.implode(',', self::COLUMNS).') VALUES '.implode(',', array_fill(0, \count($rows), $one));
        $params = [];
        $types = [];
        foreach ($rows as $row) {
            foreach (self::COLUMNS as $c) {
                if (isset(self::BINARY[$c])) {
                    // the product's encoding on every platform: the Doctrine "uuid" type (on SQLite not a BLOB)
                    $params[] = \is_string($row[$c]) ? Uuid::fromBinary($row[$c]) : null;
                    $types[] = 'uuid';
                    continue;
                }
                $params[] = $row[$c];
                $types[] = \is_int($row[$c]) ? ParameterType::INTEGER : (null === $row[$c] ? ParameterType::NULL : ParameterType::STRING);
            }
        }

        return (int) $connection->executeStatement($sql, $params, $types);
    }
}
