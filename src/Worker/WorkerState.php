<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

/**
 * Local state of one logical worker in its receiving process. Collected between the
 * throttled registry writes; the counters since the start stay in the process when the cache fails and are written
 * after the next successful write. Bounded snapshot (no payloads, no labels, class names only for tracked
 * deliveries).
 *
 * @internal
 */
final class WorkerState
{
    public const int MAX_ACTIVE_LISTED = 50;
    public const int MAX_NAMES = 100;
    private const int MAX_NAME_LENGTH = 255;

    /** @var array<string, array{transport: string, received_at_ms: int, tracked: bool, message_class: ?string}> */
    public array $active = [];
    /** @var array<string, int> */
    public array $counters;
    /** @var array<string, array{since_ms: int, expected_end_ms: ?int}> */
    public array $cooldowns = [];
    /** @var array<string, array{count: int, last_ms: int}> */
    public array $rateLimits = [];
    public int $executorJournalErrors = 0;
    public int $executorJournalDropped = 0;
    public bool $stopping = false;

    /**
     * @param list<string>      $transports
     * @param list<string>|null $queues
     */
    public function __construct(
        public readonly string $id,
        public readonly string $host,
        public readonly int $pid,
        public readonly int $startedAtMs,
        public readonly ?string $applicationVersion,
        public readonly array $transports,
        public readonly ?array $queues,
        public readonly ?int $concurrency,
    ) {
        $this->counters = array_fill_keys(DeliveryOutcome::COUNTERS, 0);
    }

    public function received(string $key, string $transport, int $receivedAtMs, bool $tracked, ?string $messageClass): void
    {
        ++$this->counters['received'];
        $this->active[$key] = ['transport' => $transport, 'received_at_ms' => $receivedAtMs, 'tracked' => $tracked, 'message_class' => $tracked && null !== $messageClass ? self::name($messageClass) : null];
        unset($this->cooldowns[$transport]); // the next actual receive ends an observed cooldown
    }

    public function notHandled(): void
    {
        ++$this->counters['received'];
        ++$this->counters['not_handled'];
    }

    public function completed(string $key, string $category): bool
    {
        if (!isset($this->active[$key]) || !isset($this->counters[$category]) || 'received' === $category) {
            return false;
        }
        unset($this->active[$key]);
        ++$this->counters[$category];

        return true;
    }

    public function busy(): bool
    {
        return [] !== $this->active;
    }

    /**
     * @param array{errors: int, dropped: int, breaker_open: bool} $journal receiving process values
     *
     * @return array<string, mixed>
     */
    public function snapshot(int $nowMs, array $journal): array
    {
        $active = array_values($this->active);
        usort($active, static fn (array $a, array $b): int => $a['received_at_ms'] <=> $b['received_at_ms']);
        $limit = self::memoryLimit();

        return [
            'v' => 1,
            'id' => $this->id,
            'host' => self::name($this->host),
            'pid' => $this->pid,
            'started_at_ms' => $this->startedAtMs,
            'last_seen_at_ms' => $nowMs,
            'lifecycle' => $this->stopping ? 'stopping' : 'running',
            'application_version' => null === $this->applicationVersion ? null : self::name($this->applicationVersion),
            'transports' => array_map(self::name(...), \array_slice($this->transports, 0, self::MAX_NAMES)),
            'queues' => null === $this->queues ? null : array_map(self::name(...), \array_slice($this->queues, 0, self::MAX_NAMES)),
            'concurrency' => $this->concurrency,
            'active' => \array_slice($active, 0, self::MAX_ACTIVE_LISTED), // the oldest ones: they decide "possibly stalled"
            'active_count' => \count($active),
            'active_truncated' => \count($active) > self::MAX_ACTIVE_LISTED,
            'counters' => $this->counters,
            'cooldowns' => \array_slice($this->cooldowns, 0, self::MAX_NAMES, true),
            'rate_limits' => \array_slice($this->rateLimits, 0, self::MAX_NAMES, true),
            'memory' => ['usage' => memory_get_usage(), 'peak' => memory_get_peak_usage(), 'limit' => $limit],
            'journal' => $journal + ['executor_errors' => $this->executorJournalErrors, 'executor_dropped' => $this->executorJournalDropped],
        ];
    }

    private static function name(string $value): string
    {
        return mb_substr($value, 0, self::MAX_NAME_LENGTH);
    }

    private static function memoryLimit(): ?int
    {
        $value = trim((string) \ini_get('memory_limit'));
        if ('' === $value || '-1' === $value || 1 !== preg_match('/^(\d+)([kmg]?)$/i', $value, $match)) {
            return null;
        }

        return (int) $match[1] * match (strtolower($match[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
    }
}
