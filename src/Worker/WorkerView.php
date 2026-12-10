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
 * Read model of one observed worker (receiving process of messenger:consume): activity
 * and freshness separately, operative counters since the worker start, strictly separate from journal
 * statistics. Untracked deliveries carry no message class.
 */
final readonly class WorkerView
{
    /**
     * @param list<string>                                                                                      $transports
     * @param list<string>|null                                                                                 $queues
     * @param list<array{transport: string, received_at_ms: int, tracked: bool, message_class: ?string}>        $activeDeliveries
     * @param array<string, int>                                                                                $counters
     * @param array<string, array{since_ms: int, expected_end_ms: ?int, expected_end_passed: bool}>             $cooldowns        expected end derived from the native cooldown status, not evented
     * @param array<string, array{count: int, last_ms: int}>                                                    $rateLimits
     * @param array{usage: int, peak: int, limit: ?int}                                                         $memory           indicative process values
     * @param array{errors: int, dropped: int, executor_errors: int, executor_dropped: int, breaker_open: bool} $journal
     */
    public function __construct(
        public string $id,
        public string $host,
        public int $pid,
        public int $startedAtMs,
        public int $lastSeenAtMs,
        public ?int $ageSeconds,
        public WorkerActivity $activity,
        public WorkerFreshness $freshness,
        public bool $possiblyStalled,
        public bool $stopping,
        public ?string $applicationVersion,
        public array $transports,
        public ?array $queues,
        public ?int $concurrency,
        public array $activeDeliveries,
        public int $activeCount,
        public bool $activeTruncated,
        public array $counters,
        public array $cooldowns,
        public array $rateLimits,
        public array $memory,
        public array $journal,
    ) {
    }

    public function label(): string
    {
        return $this->host.':'.$this->pid;
    }

    /**
     * Relay operations are forwardings, not business executions: a worker is labeled by what it observed.
     */
    public function role(): string
    {
        $relay = ($this->counters['relay_forwarded'] ?? 0) + ($this->counters['relay_failed'] ?? 0);
        $other = ($this->counters['received'] ?? 0) - $relay - $this->activeCount;

        return match (true) {
            $relay > 0 && $other > 0 => 'mixed',
            $relay > 0 => 'relay',
            default => 'worker',
        };
    }

    /**
     * Defensive reading of a stored snapshot; null for a structurally invalid entry (shown as a missing entry).
     *
     * @param array<mixed> $data
     */
    public static function fromSnapshot(array $data, int $nowMs, int $staleAfter, int $stalledAfter): ?self
    {
        $id = $data['id'] ?? null;
        $host = $data['host'] ?? null;
        $pid = $data['pid'] ?? null;
        $started = $data['started_at_ms'] ?? null;
        $seen = $data['last_seen_at_ms'] ?? null;
        if (1 !== ($data['v'] ?? null) || !\is_string($id) || !\is_string($host) || !\is_int($pid) || !\is_int($started) || !\is_int($seen)) {
            return null;
        }
        $active = [];
        $oldest = null;
        foreach (\is_array($data['active'] ?? null) ? $data['active'] : [] as $delivery) {
            if (!\is_array($delivery) || !\is_string($delivery['transport'] ?? null) || !\is_int($delivery['received_at_ms'] ?? null)) {
                continue;
            }
            $tracked = true === ($delivery['tracked'] ?? null);
            $class = $delivery['message_class'] ?? null;
            $active[] = ['transport' => $delivery['transport'], 'received_at_ms' => $delivery['received_at_ms'], 'tracked' => $tracked, 'message_class' => $tracked && \is_string($class) ? $class : null];
            $oldest = null === $oldest ? $delivery['received_at_ms'] : min($oldest, $delivery['received_at_ms']);
        }
        $activeCount = \is_int($data['active_count'] ?? null) ? max($data['active_count'], \count($active)) : \count($active);
        $counters = [];
        foreach (\is_array($data['counters'] ?? null) ? $data['counters'] : [] as $name => $value) {
            if (\is_string($name) && \is_int($value)) {
                $counters[$name] = $value;
            }
        }
        $cooldowns = [];
        foreach (\is_array($data['cooldowns'] ?? null) ? $data['cooldowns'] : [] as $transport => $cooldown) {
            if (\is_string($transport) && \is_array($cooldown) && \is_int($cooldown['since_ms'] ?? null)) {
                $end = \is_int($cooldown['expected_end_ms'] ?? null) ? $cooldown['expected_end_ms'] : null;
                $cooldowns[$transport] = ['since_ms' => $cooldown['since_ms'], 'expected_end_ms' => $end, 'expected_end_passed' => null !== $end && $end <= $nowMs];
            }
        }
        $rateLimits = [];
        foreach (\is_array($data['rate_limits'] ?? null) ? $data['rate_limits'] : [] as $transport => $limit) {
            if (\is_string($transport) && \is_array($limit) && \is_int($limit['count'] ?? null) && \is_int($limit['last_ms'] ?? null)) {
                $rateLimits[$transport] = ['count' => $limit['count'], 'last_ms' => $limit['last_ms']];
            }
        }
        $memory = \is_array($data['memory'] ?? null) ? $data['memory'] : [];
        $journal = \is_array($data['journal'] ?? null) ? $data['journal'] : [];
        $age = $seen <= $nowMs ? intdiv($nowMs - $seen, 1000) : null;
        $busy = $activeCount > 0;

        return new self(
            $id,
            $host,
            $pid,
            $started,
            $seen,
            $age,
            $busy ? WorkerActivity::Busy : WorkerActivity::Idle,
            match (true) {
                null === $age => WorkerFreshness::Unknown, // last observation in the future (clock skew between hosts)
                $age < $staleAfter => WorkerFreshness::Fresh,
                default => WorkerFreshness::Stale,
            },
            $busy && null !== $oldest && $nowMs - $oldest > $stalledAfter * 1000,
            'stopping' === ($data['lifecycle'] ?? null),
            \is_string($data['application_version'] ?? null) ? $data['application_version'] : null,
            array_values(array_filter(\is_array($data['transports'] ?? null) ? $data['transports'] : [], 'is_string')),
            \is_array($data['queues'] ?? null) ? array_values(array_filter($data['queues'], 'is_string')) : null,
            \is_int($data['concurrency'] ?? null) && $data['concurrency'] > 0 ? $data['concurrency'] : null, // unknown, never 0
            $active,
            $activeCount,
            true === ($data['active_truncated'] ?? null),
            $counters,
            $cooldowns,
            $rateLimits,
            ['usage' => \is_int($memory['usage'] ?? null) ? $memory['usage'] : 0, 'peak' => \is_int($memory['peak'] ?? null) ? $memory['peak'] : 0, 'limit' => \is_int($memory['limit'] ?? null) ? $memory['limit'] : null],
            [
                'errors' => \is_int($journal['errors'] ?? null) ? $journal['errors'] : 0,
                'dropped' => \is_int($journal['dropped'] ?? null) ? $journal['dropped'] : 0,
                'executor_errors' => \is_int($journal['executor_errors'] ?? null) ? $journal['executor_errors'] : 0,
                'executor_dropped' => \is_int($journal['executor_dropped'] ?? null) ? $journal['executor_dropped'] : 0,
                'breaker_open' => true === ($journal['breaker_open'] ?? null),
            ],
        );
    }
}
