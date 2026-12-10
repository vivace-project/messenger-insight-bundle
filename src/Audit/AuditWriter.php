<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Audit-first persistence on the independent Insight connection:
 *
 *  - begin(): INSERT of the "pending" entry in autocommit mode; an open transaction on the audit connection is refused
 *    (the entry would not be durable before the mutation, and a later rollback must not remove it);
 *  - finish(): UPDATE only from "pending" to the final status; a failing update is reported to the caller, who never
 *    repeats the mutation - the entry stays recognizable as pending (unclear completion).
 *
 * Details are bounded structured data without payloads, handler results or secrets; a cut is marked explicitly.
 *
 * @internal
 */
final class AuditWriter
{
    /** Maximum encoded size of the details: a fixed bound, like the other size limits of the audit. */
    public const int MAX_DETAILS_BYTES = 16384;
    /** The details recorded before the action, kept under "request" at completion. */
    private const int MAX_REQUEST_BYTES = 4096;
    public const array FINAL_STATUSES = ['success', 'partial', 'failed', 'unknown'];

    /** @var array<string, array<string, mixed>> the details of begin() until the completion of the entry */
    private array $requests = [];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $details
     *
     * @return string the action id (UUIDv7)
     *
     * @throws AuditNotDurable when the audit connection has an open transaction
     * @throws \Throwable      when the insert fails (the action must not begin)
     */
    public function begin(string $action, ActionContext $context, string $targetType, ?string $targetIdentifier, ?string $traceId, array $details): string
    {
        if ($this->connection->isTransactionActive()) {
            throw new AuditNotDurable('Open transaction on the audit connection: the pending entry would not be durable before the mutation.');
        }
        $id = Uuid::v7();
        $this->connection->insert('messenger_audit', [
            'action_id' => $id,
            'action' => mb_substr($action, 0, 64),
            'actor_identifier' => $context->actorIdentifier,
            'source' => $context->source->value,
            'target_type' => mb_substr($targetType, 0, 32),
            'target_identifier' => null === $targetIdentifier ? null : mb_substr($targetIdentifier, 0, 255),
            'trace_id' => null !== $traceId && Uuid::isValid($traceId) ? Uuid::fromString($traceId) : null,
            'status' => 'pending',
            'created_at' => Time::now(),
            'finished_at' => null,
            'details' => self::bounded($details + (null === $context->reason ? [] : ['reason' => $context->reason])),
        ], [
            'action_id' => 'uuid',
            'trace_id' => 'uuid',
            'created_at' => 'vivace_insight_datetime_ms',
            'finished_at' => 'vivace_insight_datetime_ms',
            'details' => Types::JSON,
        ]);

        $this->requests[$id->toRfc4122()] = self::bounded($details + (null === $context->reason ? [] : ['reason' => $context->reason]));

        return $id->toRfc4122();
    }

    /**
     * @param array<string, mixed> $details
     *
     * @throws \Throwable when the entry was not updated (missing, not pending, connection failure)
     */
    public function finish(string $actionId, string $status, array $details): void
    {
        if (!\in_array($status, self::FINAL_STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid final audit status.');
        }
        // what was recorded before the action (the reason of the actor, the request) stays next to the result; a large
        // request keeps its keys with shortened values, the result keeps its room
        $request = $this->requests[$actionId] ?? $this->storedRequest($actionId);
        unset($this->requests[$actionId]);
        if ([] !== $request) {
            $details = ['request' => self::size($request) > self::MAX_REQUEST_BYTES ? self::shortened($request) + ['truncated' => true] : $request] + $details;
        }
        $updated = $this->connection->update('messenger_audit', [
            'status' => $status,
            'finished_at' => Time::now(),
            'details' => self::bounded($details),
        ], ['action_id' => Uuid::fromString($actionId), 'status' => 'pending'], [
            'finished_at' => 'vivace_insight_datetime_ms',
            'details' => Types::JSON,
            'action_id' => 'uuid',
        ]);
        if (1 !== (int) $updated) {
            throw new \RuntimeException('The audit entry was not updated (missing or no longer pending).');
        }
    }

    /**
     * Completes an entry; when that fails the entry stays "pending" as an unclear operation and the action is never
     * repeated [tech-decisions/TD-053]. Returns the audit status actually reached.
     *
     * @param array<string, mixed> $details
     */
    public function complete(string $actionId, string $status, array $details, ?LoggerInterface $logger = null): string
    {
        try {
            $this->finish($actionId, $status, $details);

            return $status;
        } catch (\Throwable $e) {
            try {
                $logger?->error('Messenger Insight could not complete an audit entry; it stays pending. The action is not repeated.', ['action_id' => $actionId, 'status' => $status, 'error_category' => $e::class]);
            } catch (\Throwable) {
            }

            return 'pending';
        }
    }

    /**
     * Bounded details: batch item results are cut first (with an explicit mark), then optional keys.
     *
     * @param array<string, mixed> $details
     *
     * @return array<string, mixed>
     */
    public static function bounded(array $details): array
    {
        if (self::size($details) <= self::MAX_DETAILS_BYTES) {
            return $details;
        }
        if (\is_array($details['items'] ?? null)) {
            $items = $details['items'];
            $total = \count($items);
            while ([] !== $items && self::size(['items' => $items, 'items_truncated' => $total] + $details) > self::MAX_DETAILS_BYTES) {
                $items = \array_slice($items, 0, max(0, intdiv(\count($items), 2)), true);
            }
            $details = ['items' => $items, 'items_truncated' => $total - \count($items)] + $details;
            if (self::size($details) <= self::MAX_DETAILS_BYTES) {
                return $details;
            }
        }
        $essential = array_intersect_key($details, array_flip(['request', 'operation', 'transport', 'message_id', 'requested', 'counts', 'reason', 'duplicate_possible', 'aborted', 'deduplicated_count']));

        return ['truncated' => true] + (self::size($essential) <= self::MAX_DETAILS_BYTES - 32 ? $essential : []);
    }

    /**
     * The stored details of a pending entry (an entry begun by another instance); empty when they cannot be read.
     *
     * @return array<string, mixed>
     */
    private function storedRequest(string $actionId): array
    {
        try {
            $stored = $this->connection->fetchOne('SELECT details FROM messenger_audit WHERE action_id = ? AND status = ?', [Uuid::fromString($actionId), 'pending'], ['uuid', 'string']);
        } catch (\Throwable) {
            return []; // the completion itself decides whether the entry can still be updated
        }
        $decoded = \is_string($stored) ? json_decode($stored, true) : $stored;
        $request = [];
        foreach (\is_array($decoded) ? $decoded : [] as $key => $value) {
            $request[(string) $key] = $value;
        }

        return $request;
    }

    /**
     * Lists cut to their first entries with a count of the rest, texts cut, nesting limited: every key stays.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function shortened(array $data, int $depth = 0): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = self::shortenedValue($value, $depth);
        }

        return $result;
    }

    private static function shortenedValue(mixed $value, int $depth): mixed
    {
        if (\is_string($value)) {
            return mb_strlen($value) > 120 ? mb_substr($value, 0, 120).'...' : $value;
        }
        if (!\is_array($value)) {
            return $value;
        }
        if ($depth >= 3) {
            return '...';
        }
        if (array_is_list($value)) {
            $items = array_map(static fn (mixed $item): mixed => self::shortenedValue($item, $depth + 1), \array_slice($value, 0, 10));

            return \count($value) > 10 ? [...$items, \sprintf('... %d more', \count($value) - 10)] : $items;
        }

        return self::shortened($value, $depth + 1);
    }

    /**
     * @param array<string, mixed> $details
     */
    private static function size(array $details): int
    {
        return \strlen(json_encode($details, \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}');
    }
}
