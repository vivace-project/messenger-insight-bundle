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
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;

/**
 * Public read service of the execution journal [tech-decisions/TD-091]: the keyset list, the separately authorized
 * detail and bounded related queries. DBAL projections with a fixed slim column list, no COUNT, no OFFSET, no N+1
 * queries and no hydration of ORM entities; binary UUID columns with the binary encoding of the write path. Payload only with
 * ReadAccess::withPayload() - the backend and direct callers follow the same rule.
 */
final class ExecutionRepository
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 500;
    public const int RELATED_LIMIT = 200;
    public const int SUMMARY_LENGTH = 120;
    private const string TABLE = 'messenger_execution';
    private const string PROJECTION = 'id, execution_id, trace_id, attempt, message_class, label, tags, transport, execution_mode, outcome, skip_reason, finished_at, wait_ms, queue_latency_ms, run_ms, worker, bus, application_version, memory_peak, schedule_run_id, error_class';

    /** The export projection: the list columns, every id, the error class and message; never a payload, handler results or error details. */
    private const string EXPORT_PROJECTION = 'id, execution_id, trace_id, attempt, outcome, skip_reason, finished_at, message_class, label, tags, transport, execution_mode, bus, worker, worker_id, application_version, wait_ms, queue_latency_ms, run_ms, memory_peak, message_id, correlation_id, causation_id, schedule_name, schedule_task_id, schedule_run_id, schedule_triggered_at, schedule_manual, error_class, error_message';
    private const int EXPORT_BATCH = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly KeysetCursor $cursors,
    ) {
    }

    /**
     * The highest row id now: an export counts and reads only rows up to it, so rows written meanwhile never push a
     * counted row out of a limited result.
     */
    public function maxId(): int
    {
        return self::int($this->connection->fetchOne(\sprintf('SELECT MAX(id) FROM %s', self::TABLE)));
    }

    /**
     * The number of matching executions, counted up to $max + 1 rows (a limit check without a full count).
     *
     * @param ?int $upToId only rows with an id up to this one (see maxId())
     */
    public function countUpTo(ExecutionFilter $filter, int $max, ?int $upToId = null): int
    {
        $criteria = self::upTo(ExecutionCriteria::of($filter), $upToId);
        $value = $this->connection->fetchOne(
            \sprintf('SELECT COUNT(*) FROM (SELECT 1 FROM %s WHERE %s LIMIT %d) bounded', self::TABLE, $criteria->sql(), $max + 1),
            $criteria->params,
            $criteria->types,
        );

        return self::int($value);
    }

    /**
     * At most $max export rows of a filter, newest first, read in keyset batches (no OFFSET; rows written meanwhile
     * may or may not appear: no snapshot consistency). Times in UTC (ISO 8601 with milliseconds), ids as RFC 4122
     * strings, tags as a list.
     *
     * @param ?int $upToId only rows with an id up to this one (see maxId())
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function exportRows(ExecutionFilter $filter, int $max, ?int $upToId = null): \Generator
    {
        $base = self::upTo(ExecutionCriteria::of($filter), $upToId);
        $position = null;
        $emitted = 0;
        while ($emitted < $max) {
            $criteria = null === $position ? $base : $base->with('(finished_at < ? OR (finished_at = ? AND id < ?))', [$position[0], $position[0], $position[1]], [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER]);
            $rows = $this->connection->fetchAllAssociative(
                \sprintf('SELECT %s FROM %s WHERE %s ORDER BY finished_at DESC, id DESC LIMIT %d', self::EXPORT_PROJECTION, self::TABLE, $criteria->sql(), min(self::EXPORT_BATCH, $max - $emitted)),
                $criteria->params,
                $criteria->types,
            );
            foreach ($rows as $row) {
                yield $this->exportRow($row);
                ++$emitted;
            }
            if (\count($rows) < self::EXPORT_BATCH) {
                return;
            }
            $last = $rows[\count($rows) - 1];
            $position = [self::string($last['finished_at'] ?? ''), self::int($last['id'] ?? 0)];
        }
    }

    /**
     * One page sorted by finished_at DESC, id DESC; limit + 1 rows decide whether a further page exists. An invalid
     * cursor restarts at the first page (cursorRejected).
     */
    public function list(ExecutionFilter $filter, ?string $cursor = null, int $limit = self::DEFAULT_LIMIT): ExecutionPage
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidFilter('limit', 'out_of_range');
        }
        $hash = $filter->hash();
        $position = null;
        $rejected = false;
        if (null !== $cursor && '' !== $cursor) {
            try {
                $position = $this->cursors->decode($cursor, $hash);
            } catch (InvalidCursor) {
                $rejected = true;
            }
        }
        $criteria = ExecutionCriteria::of($filter);
        $before = KeysetCursor::BEFORE === ($position['direction'] ?? null);
        if (null !== $position) {
            $time = $this->connection->convertToPHPValue($position['finishedAt'], UtcDateTimeMsType::NAME);
            $operator = $before ? '>' : '<';
            $criteria = $criteria->with(
                \sprintf('(finished_at %1$s ? OR (finished_at = ? AND id %1$s ?))', $operator),
                [$time, $time, $position['id']],
                [UtcDateTimeMsType::NAME, UtcDateTimeMsType::NAME, ParameterType::INTEGER],
            );
        }
        $order = $before ? 'finished_at ASC, id ASC' : 'finished_at DESC, id DESC';
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT %s FROM %s WHERE %s ORDER BY %s LIMIT %d', self::PROJECTION, self::TABLE, $criteria->sql(), $order, $limit + 1),
            $criteria->params,
            $criteria->types,
        );
        $more = \count($rows) > $limit;
        $items = array_map($this->item(...), \array_slice($rows, 0, $limit));
        if ($before) {
            $items = array_reverse($items);
        }
        if ([] === $items) {
            return new ExecutionPage([], $limit, null, null, $rejected);
        }
        $first = $items[0];
        $last = $items[\count($items) - 1];
        // forward: older rows exist when more rows came back; backward: older rows exist (we came from there)
        $hasOlder = $before ? true : $more;
        $hasNewer = $before ? $more : null !== $position;

        return new ExecutionPage(
            $items,
            $limit,
            $hasOlder ? $this->cursors->encode(self::time($last->finishedAt), $last->id, KeysetCursor::AFTER, $hash) : null,
            $hasNewer ? $this->cursors->encode(self::time($first->finishedAt), $first->id, KeysetCursor::BEFORE, $hash) : null,
            $rejected,
        );
    }

    /**
     * The latest executions of a filter (dashboard): the slim projection, optionally with the error message cut to
     * 120 characters, without cursor.
     *
     * @return list<ExecutionListItem>
     */
    public function latest(ExecutionFilter $filter, int $limit = 10, bool $errorSummary = false): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidFilter('limit', 'out_of_range');
        }
        $criteria = ExecutionCriteria::of($filter);
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT %s%s FROM %s WHERE %s ORDER BY finished_at DESC, id DESC LIMIT %d', self::PROJECTION, $errorSummary ? ', SUBSTR(error_message, 1, '.self::SUMMARY_LENGTH.') AS error_summary' : '', self::TABLE, $criteria->sql(), $limit),
            $criteria->params,
            $criteria->types,
        );

        return array_map($this->item(...), $rows);
    }

    /**
     * The detail of one execution by its execution id; null when it does not exist (or the id is no UUID).
     */
    public function find(string $executionId, ReadAccess $access): ?ExecutionDetail
    {
        if (!Uuid::isValid($executionId)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT %s, message_id, correlation_id, causation_id, worker_id, dispatched_at, queued_at, available_at, received_at, started_at, redelivery_count, error_message, error_details, handlers, schedule_name, schedule_task_id, schedule_triggered_at, schedule_manual, %s FROM %s WHERE execution_id = ?', self::PROJECTION, $access->payload ? 'payload' : 'payload IS NOT NULL AS has_payload', self::TABLE),
            [Uuid::fromString($executionId)],
            ['uuid'],
        );
        if (false === $row) {
            return null;
        }
        $payload = $access->payload ? self::json($row['payload'] ?? null) : null;
        $stored = $access->payload ? null !== ($row['payload'] ?? null) : self::bool($row['has_payload'] ?? false);

        return new ExecutionDetail(
            $this->item($row),
            self::string($row['message_id'] ?? ''),
            self::string($row['correlation_id'] ?? ''),
            self::string($row['causation_id'] ?? ''),
            self::uuid($row['worker_id'] ?? null),
            $this->date($row['dispatched_at'] ?? null),
            $this->date($row['queued_at'] ?? null),
            $this->date($row['available_at'] ?? null),
            $this->date($row['received_at'] ?? null),
            $this->date($row['started_at'] ?? null),
            self::nullableInt($row['redelivery_count'] ?? null),
            null === ($row['error_message'] ?? null) ? null : self::string($row['error_message']),
            self::json($row['error_details'] ?? null),
            array_values(self::json($row['handlers'] ?? null) ?? []),
            !$stored ? ExecutionDetail::PAYLOAD_NOT_CAPTURED : ($access->payload ? ExecutionDetail::PAYLOAD_AVAILABLE : ExecutionDetail::PAYLOAD_HIDDEN),
            $payload,
            self::string($row['schedule_name'] ?? ''),
            self::string($row['schedule_task_id'] ?? ''),
            $this->date($row['schedule_triggered_at'] ?? null),
            self::bool($row['schedule_manual'] ?? false),
        );
    }

    /**
     * Executions with the same trace, message id, correlation or scheduler run, oldest first, at most $limit (200).
     */
    public function related(string $kind, string $value, int $limit = self::RELATED_LIMIT): RelatedExecutions
    {
        if ($limit < 1 || $limit > self::RELATED_LIMIT) {
            throw new InvalidFilter('limit', 'out_of_range');
        }
        [$column, $param, $type] = match ($kind) {
            RelatedExecutions::TRACE => ['trace_id', Uuid::isValid($value) ? Uuid::fromString($value) : null, 'uuid'],
            RelatedExecutions::RUN => ['schedule_run_id', Uuid::isValid($value) ? Uuid::fromString($value) : null, 'uuid'],
            RelatedExecutions::MESSAGE => ['message_id', '' === $value ? null : $value, ParameterType::STRING],
            RelatedExecutions::CORRELATION => ['correlation_id', '' === $value ? null : $value, ParameterType::STRING],
            default => throw new InvalidFilter('related', 'unknown_kind'),
        };
        if (null === $param) {
            return new RelatedExecutions($kind, [], $limit, false);
        }
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT %s FROM %s WHERE %s = ? ORDER BY finished_at ASC, id ASC LIMIT %d', self::PROJECTION, self::TABLE, $column, $limit + 1),
            [$param],
            [$type],
        );

        return new RelatedExecutions($kind, array_map($this->item(...), \array_slice($rows, 0, $limit)), $limit, \count($rows) > $limit);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function item(array $row): ExecutionListItem
    {
        $finished = $this->date($row['finished_at'] ?? null);
        \assert(null !== $finished, 'finished_at is not nullable');
        $tags = self::json($row['tags'] ?? null) ?? [];

        return new ExecutionListItem(
            self::int($row['id'] ?? 0),
            self::uuid($row['execution_id'] ?? null) ?? '',
            self::uuid($row['trace_id'] ?? null) ?? '',
            self::nullableInt($row['attempt'] ?? null),
            self::string($row['message_class'] ?? ''),
            null === ($row['label'] ?? null) ? null : self::string($row['label']),
            array_values(array_filter($tags, \is_string(...))),
            self::string($row['transport'] ?? ''),
            self::string($row['execution_mode'] ?? ''),
            self::string($row['outcome'] ?? ''),
            self::string($row['skip_reason'] ?? ''),
            $finished,
            self::nullableInt($row['wait_ms'] ?? null),
            self::nullableInt($row['queue_latency_ms'] ?? null),
            self::nullableInt($row['run_ms'] ?? null),
            self::string($row['worker'] ?? ''),
            self::string($row['bus'] ?? ''),
            self::string($row['application_version'] ?? ''),
            self::nullableInt($row['memory_peak'] ?? null),
            self::uuid($row['schedule_run_id'] ?? null),
            self::string($row['error_class'] ?? ''),
            \is_string($row['error_summary'] ?? null) ? $row['error_summary'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function exportRow(array $row): array
    {
        $text = static fn (mixed $value): ?string => \is_scalar($value) && '' !== (string) $value ? (string) $value : null;
        $iso = fn (mixed $value): ?string => $this->date($value)?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z');
        $tags = self::json($row['tags'] ?? null) ?? [];

        return [
            'execution_id' => self::uuid($row['execution_id'] ?? null),
            'trace_id' => self::uuid($row['trace_id'] ?? null),
            'attempt' => self::nullableInt($row['attempt'] ?? null),
            'outcome' => self::string($row['outcome'] ?? ''),
            'skip_reason' => $text($row['skip_reason'] ?? null),
            'finished_at' => $iso($row['finished_at'] ?? null),
            'message_class' => self::string($row['message_class'] ?? ''),
            'label' => $text($row['label'] ?? null),
            'tags' => array_values(array_filter($tags, \is_string(...))),
            'transport' => $text($row['transport'] ?? null),
            'execution_mode' => self::string($row['execution_mode'] ?? ''),
            'bus' => $text($row['bus'] ?? null),
            'worker' => $text($row['worker'] ?? null),
            'worker_id' => self::uuid($row['worker_id'] ?? null),
            'application_version' => $text($row['application_version'] ?? null),
            'wait_ms' => self::nullableInt($row['wait_ms'] ?? null),
            'queue_latency_ms' => self::nullableInt($row['queue_latency_ms'] ?? null),
            'run_ms' => self::nullableInt($row['run_ms'] ?? null),
            'memory_peak' => self::nullableInt($row['memory_peak'] ?? null),
            'message_id' => $text($row['message_id'] ?? null),
            'correlation_id' => $text($row['correlation_id'] ?? null),
            'causation_id' => $text($row['causation_id'] ?? null),
            'schedule_name' => $text($row['schedule_name'] ?? null),
            'schedule_task_id' => $text($row['schedule_task_id'] ?? null),
            'schedule_run_id' => self::uuid($row['schedule_run_id'] ?? null),
            'schedule_triggered_at' => $iso($row['schedule_triggered_at'] ?? null),
            'schedule_manual' => self::bool($row['schedule_manual'] ?? false),
            'error_class' => $text($row['error_class'] ?? null),
            'error_message' => $text($row['error_message'] ?? null),
        ];
    }

    private static function upTo(ExecutionCriteria $criteria, ?int $upToId): ExecutionCriteria
    {
        return null === $upToId ? $criteria : $criteria->with('id <= ?', [$upToId], [ParameterType::INTEGER]);
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        $date = $this->connection->convertToPHPValue($value, UtcDateTimeMsType::NAME);

        return $date instanceof \DateTimeImmutable ? $date : null;
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private static function uuid(mixed $value): ?string
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        return 16 === \strlen($value) ? Uuid::fromBinary($value)->toRfc4122() : (Uuid::isValid($value) ? Uuid::fromString($value)->toRfc4122() : null);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function json(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }
        if (\is_array($value)) {
            return $value;
        }
        if (!\is_string($value)) {
            return null;
        }
        try {
            $decoded = json_decode($value, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) ? $decoded : null;
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function bool(mixed $value): bool
    {
        return true === $value || 1 === $value || '1' === $value;
    }
}
