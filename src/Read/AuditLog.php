<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;

/**
 * Read-only access to the administrative audit with the slim projection of the execution list: keyset pages by
 * created_at DESC, id DESC without COUNT, exact filters, the separately loaded entry with its bounded details. There is
 * no write path here; audit entries are never edited.
 */
final class AuditLog
{
    public const string SORT = 'created_at_desc_id_desc';
    public const int MAX_LIMIT = 500;
    private const string TABLE = 'messenger_audit';
    private const string PROJECTION = 'id, action_id, action, actor_identifier, source, target_type, target_identifier, trace_id, status, created_at, finished_at';

    public function __construct(
        private readonly Connection $connection,
        private readonly KeysetCursor $cursors,
    ) {
    }

    /**
     * @param array{from?: ?\DateTimeImmutable, until?: ?\DateTimeImmutable, actions?: list<string>, actor?: ?string, sources?: list<string>, statuses?: list<string>, target_type?: ?string, target?: ?string, trace?: ?string} $filter
     *
     * @return array{items: list<array<string, mixed>>, next: ?string, previous: ?string, rejected: bool}
     */
    public function list(array $filter, ?string $cursor, int $limit = 50): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidFilter('limit', 'out_of_range');
        }
        [$where, $params, $types] = self::where($filter);
        $hash = hash('sha256', serialize(array_map(static fn (mixed $v): mixed => $v instanceof \DateTimeInterface ? $v->format('U.v') : $v, $filter)));
        $position = null;
        $rejected = false;
        if (null !== $cursor && '' !== $cursor) {
            try {
                $position = $this->cursors->decode($cursor, $hash, self::SORT);
            } catch (InvalidCursor) {
                $rejected = true;
            }
        }
        $before = KeysetCursor::BEFORE === ($position['direction'] ?? null);
        if (null !== $position) {
            $time = $this->connection->convertToPHPValue($position['finishedAt'], UtcDateTimeMsType::NAME);
            $op = $before ? '>' : '<';
            $where[] = \sprintf('(created_at %1$s ? OR (created_at = ? AND id %1$s ?))', $op);
            $params = [...$params, $time, $time, $position['id']];
            $types = [...$types, UtcDateTimeMsType::NAME, UtcDateTimeMsType::NAME, ParameterType::INTEGER];
        }
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT %s FROM %s WHERE %s ORDER BY %s LIMIT %d', self::PROJECTION, self::TABLE, [] === $where ? '1 = 1' : implode(' AND ', $where), $before ? 'created_at ASC, id ASC' : 'created_at DESC, id DESC', $limit + 1),
            $params,
            $types,
        );
        $more = \count($rows) > $limit;
        $items = array_map($this->item(...), \array_slice($rows, 0, $limit));
        if ($before) {
            $items = array_reverse($items);
        }
        if ([] === $items) {
            return ['items' => [], 'next' => null, 'previous' => null, 'rejected' => $rejected];
        }
        $first = $items[0];
        $last = $items[\count($items) - 1];
        $key = static fn (array $item): string => $item['created_at'] instanceof \DateTimeImmutable ? $item['created_at']->format('Y-m-d H:i:s.v') : '';

        return [
            'items' => $items,
            'next' => ($before || $more) ? $this->cursors->encode($key($last), \is_int($last['id']) ? $last['id'] : 0, KeysetCursor::AFTER, $hash, self::SORT) : null,
            'previous' => ($before ? $more : null !== $position) ? $this->cursors->encode($key($first), \is_int($first['id']) ? $first['id'] : 0, KeysetCursor::BEFORE, $hash, self::SORT) : null,
            'rejected' => $rejected,
        ];
    }

    /**
     * The number of matching entries, counted up to $max + 1 rows (a limit check without a full count).
     *
     * @param array{from?: ?\DateTimeImmutable, until?: ?\DateTimeImmutable, actions?: list<string>, actor?: ?string, sources?: list<string>, statuses?: list<string>, target_type?: ?string, target?: ?string, trace?: ?string} $filter
     * @param ?int                                                                                                                                                                                                               $upToId only entries with an id up to this one (see maxId()): an export never contains its own entry
     */
    public function countUpTo(array $filter, int $max, ?int $upToId = null): int
    {
        [$where, $params, $types] = self::upTo(self::where($filter), $upToId);
        $value = $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM (SELECT 1 FROM %s WHERE %s LIMIT %d) bounded', self::TABLE, [] === $where ? '1 = 1' : implode(' AND ', $where), $max + 1), $params, $types);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * At most $max entries with their bounded details, newest first, in keyset batches; times in UTC (ISO 8601 with
     * milliseconds).
     *
     * @param array{from?: ?\DateTimeImmutable, until?: ?\DateTimeImmutable, actions?: list<string>, actor?: ?string, sources?: list<string>, statuses?: list<string>, target_type?: ?string, target?: ?string, trace?: ?string} $filter
     * @param ?int                                                                                                                                                                                                               $upToId only entries with an id up to this one (see maxId())
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function exportRows(array $filter, int $max, ?int $upToId = null): \Generator
    {
        [$where, $params, $types] = self::upTo(self::where($filter), $upToId);
        $position = null;
        $emitted = 0;
        $iso = static fn (mixed $value): ?string => $value instanceof \DateTimeImmutable ? $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z') : null;
        while ($emitted < $max) {
            $keyset = null === $position ? [] : ['(created_at < ? OR (created_at = ? AND id < ?))'];
            $rows = $this->connection->fetchAllAssociative(
                \sprintf('SELECT %s, details FROM %s WHERE %s ORDER BY created_at DESC, id DESC LIMIT %d', self::PROJECTION, self::TABLE, [] === [...$where, ...$keyset] ? '1 = 1' : implode(' AND ', [...$where, ...$keyset]), min(500, $max - $emitted)),
                null === $position ? $params : [...$params, $position[0], $position[0], $position[1]],
                null === $position ? $types : [...$types, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $item = $this->item($row);
                $details = \is_string($row['details'] ?? null) ? json_decode($row['details'], true) : null;
                yield [
                    'action_id' => $item['action_id'],
                    'created_at' => $iso($item['created_at']),
                    'finished_at' => $iso($item['finished_at']),
                    'action' => $item['action'],
                    'status' => $item['status'],
                    'source' => $item['source'],
                    'actor_identifier' => $item['actor_identifier'],
                    'target_type' => $item['target_type'],
                    'target_identifier' => $item['target_identifier'],
                    'trace_id' => $item['trace_id'],
                    'details' => \is_array($details) ? $details : null,
                ];
                ++$emitted;
            }
            if (\count($rows) < 500) {
                return;
            }
            $last = $rows[\count($rows) - 1];
            $position = [\is_scalar($last['created_at'] ?? null) ? (string) $last['created_at'] : '', is_numeric($last['id'] ?? null) ? (int) $last['id'] : 0];
        }
    }

    /**
     * The highest entry id now (see countUpTo()).
     */
    public function maxId(): int
    {
        $value = $this->connection->fetchOne(\sprintf('SELECT MAX(id) FROM %s', self::TABLE));

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array{0: list<string>, 1: list<mixed>, 2: list<ParameterType|ArrayParameterType|string>} $where
     *
     * @return array{0: list<string>, 1: list<mixed>, 2: list<ParameterType|ArrayParameterType|string>}
     */
    private static function upTo(array $where, ?int $upToId): array
    {
        return null === $upToId ? $where : [[...$where[0], 'id <= ?'], [...$where[1], $upToId], [...$where[2], ParameterType::INTEGER]];
    }

    /**
     * One entry with its bounded details; null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $actionId): ?array
    {
        if (!Uuid::isValid($actionId)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(\sprintf('SELECT %s, details FROM %s WHERE action_id = ?', self::PROJECTION, self::TABLE), [Uuid::fromString($actionId)], ['uuid']);
        if (false === $row) {
            return null;
        }
        $item = $this->item($row);
        $details = \is_string($row['details'] ?? null) ? json_decode($row['details'], true) : null;
        $item['details'] = \is_array($details) ? $details : null;

        return $item;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array{0: list<string>, 1: list<mixed>, 2: list<ParameterType|ArrayParameterType|string>}
     */
    private static function where(array $filter): array
    {
        $where = [];
        $params = [];
        $types = [];
        foreach (['from' => 'created_at >= ?', 'until' => 'created_at < ?'] as $key => $sql) {
            if (($filter[$key] ?? null) instanceof \DateTimeImmutable) {
                $where[] = $sql;
                $params[] = $filter[$key];
                $types[] = UtcDateTimeMsType::NAME;
            }
        }
        foreach (['actions' => 'action', 'sources' => 'source', 'statuses' => 'status'] as $key => $column) {
            if (\is_array($filter[$key] ?? null) && [] !== $filter[$key]) {
                $where[] = $column.' IN (?)';
                $params[] = array_values($filter[$key]);
                $types[] = ArrayParameterType::STRING;
            }
        }
        foreach (['actor' => 'actor_identifier', 'target_type' => 'target_type', 'target' => 'target_identifier'] as $key => $column) {
            if (\is_string($filter[$key] ?? null) && '' !== $filter[$key]) {
                $where[] = $column.' = ?';
                $params[] = $filter[$key];
                $types[] = ParameterType::STRING;
            }
        }
        if (\is_string($filter['trace'] ?? null) && Uuid::isValid($filter['trace'])) {
            $where[] = 'trace_id = ?';
            $params[] = Uuid::fromString($filter['trace']);
            $types[] = 'uuid';
        }

        return [$where, $params, $types];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function item(array $row): array
    {
        $uuid = static fn (mixed $v): ?string => \is_string($v) && 16 === \strlen($v) ? Uuid::fromBinary($v)->toRfc4122() : null;
        $time = fn (mixed $v): ?\DateTimeImmutable => ($d = $this->connection->convertToPHPValue($v, UtcDateTimeMsType::NAME)) instanceof \DateTimeImmutable ? $d : null;

        return [
            'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
            'action_id' => $uuid($row['action_id'] ?? null),
            'action' => \is_string($row['action'] ?? null) ? $row['action'] : '',
            'actor_identifier' => \is_string($row['actor_identifier'] ?? null) ? $row['actor_identifier'] : '',
            'source' => \is_string($row['source'] ?? null) ? $row['source'] : '',
            'target_type' => \is_string($row['target_type'] ?? null) ? $row['target_type'] : '',
            'target_identifier' => \is_string($row['target_identifier'] ?? null) ? $row['target_identifier'] : null,
            'trace_id' => $uuid($row['trace_id'] ?? null),
            'status' => \is_string($row['status'] ?? null) ? $row['status'] : '',
            'created_at' => $time($row['created_at'] ?? null),
            'finished_at' => $time($row['finished_at'] ?? null),
        ];
    }
}
