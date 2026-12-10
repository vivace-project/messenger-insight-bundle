<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeSecondType;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\LogThrottle;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Persistent schedule and task pauses in messenger_schedule_pause on the independent journal connection
 * [tech-decisions/TD-067].
 *
 * Contract:
 *  - one row per scope (schedule or task); the scope key is the SHA-256 (hex) of the canonical JSON encoding of
 *    [schedule] or [schedule, task]: fixed length, unique, independent of field lengths and index sizes;
 *  - the pause generation is identified by paused_at: re-pausing an active pause keeps it and the counters; after
 *    expiry a new generation starts with a new paused_at and reset counters;
 *  - skips are counted atomically and only for the observed generation; a stale observation never touches a newer one;
 *  - resume_at is UTC to the second, fractions rounded up; expiry is evaluated on every read (no timer);
 *  - reads use a process-local cache (default 5 s). On a database failure the last known state of the schedule applies
 *    (with expiry); without a known state the initial strategy decides (allow by default, optionally deny);
 *  - the read and skip path of the scheduler step has its own circuit breaker with the journal settings: while it is
 *    open, no scheduled message waits for the database; skips are then not counted.
 *
 * @internal
 */
final class PauseStore
{
    public const string TABLE = 'messenger_schedule_pause';
    public const int MAX_REASON = 1000;
    public const string SOURCE_FRESH = 'fresh';
    public const string SOURCE_CACHE = 'cache';
    public const string SOURCE_LAST_KNOWN = 'last_known';
    public const string SOURCE_INITIAL_UNKNOWN = 'initial_unknown';

    /** @var array<string, array{at: int, rows: array<string, PauseRow>}> schedule => cached rows by scope key, at = monotonic ns */
    private array $cache = [];
    /** @var array<string, class-string> last read failure per schedule (diagnostics) */
    private array $failures = [];
    private readonly LogThrottle $throttle;
    /** @var \Closure(): int monotonic nanoseconds */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock monotonic nanoseconds for the age of the process cache, injectable for tests
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly int $cacheTtl = 5,
        private readonly bool $initialDeny = false,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?CircuitBreaker $breaker = null,
        ?\Closure $clock = null,
    ) {
        $this->throttle = new LogThrottle();
        $this->clock = $clock ?? static fn (): int => hrtime(true);
    }

    public static function scopeKey(string $schedule, ?string $task): string
    {
        return hash('sha256', json_encode(null === $task ? [$schedule] : [$schedule, $task], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * resume_at in UTC to the second; fractions of a second are rounded up.
     */
    public static function roundUp(\DateTimeImmutable $time): \DateTimeImmutable
    {
        $utc = $time->setTimezone(new \DateTimeZone('UTC'));
        $whole = $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'));

        return '000000' === $utc->format('u') ? $whole : $whole->modify('+1 second');
    }

    /**
     * Pause decision for one scheduled message of a task (read path of the pause listener).
     */
    public function decide(string $schedule, string $task): PauseDecision
    {
        $now = Time::now();
        [$rows, $source] = $this->rows($schedule);
        if (null === $rows) {
            return new PauseDecision($this->initialDeny, null, null, $source);
        }
        foreach ([self::scopeKey($schedule, $task), self::scopeKey($schedule, null)] as $key) {
            $row = $rows[$key] ?? null;
            if (null !== $row && $row->isActive($now)) {
                return new PauseDecision(true, $key, $row->pausedAt, $source); // the most specific active scope
            }
        }

        return new PauseDecision(false, null, null, $source);
    }

    /**
     * Counts a suppressed message on the observed pause generation; false when it is no longer active or a newer
     * generation exists.
     */
    public function recordSkip(PauseDecision $decision): bool
    {
        if (null === $decision->scopeKey || null === $decision->pausedAt) {
            return false;
        }
        if (null !== $this->breaker && !$this->breaker->allowsAttempt()) {
            return false;
        }
        $now = Time::now();
        try {
            // compared to the millisecond, like the decision: a skip in the last second before resume_at still counts
            $updated = $this->connection->executeStatement(
                'UPDATE '.self::TABLE.' SET skipped_count = skipped_count + 1, last_skipped_at = ? WHERE scope_key = ? AND paused_at = ? AND (resume_at IS NULL OR resume_at > ?)',
                [$now, $decision->scopeKey, $decision->pausedAt, $now],
                [UtcDateTimeMsType::NAME, Types::STRING, UtcDateTimeMsType::NAME, UtcDateTimeMsType::NAME],
            );
            $this->breaker?->success();

            return 1 === (int) $updated;
        } catch (\Throwable $e) {
            $this->breaker?->failure();
            $this->fail('skip', $e);

            return false;
        }
    }

    /**
     * Current row of a scope, read without cache (write path, under the action lock).
     */
    public function find(string $schedule, ?string $task): ?PauseRow
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE scope_key = ?', [self::scopeKey($schedule, $task)]);

        return false === $row ? null : PauseRow::fromRow($row, $this->connection);
    }

    /**
     * Creates, updates (active) or renews (expired: new generation) the pause of a scope.
     *
     * @return 'created'|'updated'|'renewed'
     */
    public function pause(string $schedule, ?string $task, string $actor, ?string $reason, ?\DateTimeImmutable $resumeAt): string
    {
        $now = Time::now();
        $key = self::scopeKey($schedule, $task);
        $reason = self::reason($reason);
        $resume = null === $resumeAt ? null : self::roundUp($resumeAt);
        try {
            $current = $this->find($schedule, $task);
        } catch (\Throwable $e) {
            throw new PauseStoreUnavailable('The pause store could not be read; nothing was written.', 0, $e);
        }
        $types = ['paused_at' => UtcDateTimeMsType::NAME, 'resume_at' => UtcDateTimeSecondType::NAME, 'last_skipped_at' => UtcDateTimeMsType::NAME, 'skipped_count' => Types::BIGINT];
        try {
            if (null === $current) {
                $this->connection->insert(self::TABLE, ['schedule_name' => $schedule, 'task_id' => $task, 'scope_key' => $key, 'paused_at' => $now, 'paused_by' => $actor, 'reason' => $reason, 'resume_at' => $resume, 'skipped_count' => 0, 'last_skipped_at' => null], $types);

                return 'created';
            }
            $active = $current->isActive($now);
            $values = $active
                ? ['paused_by' => $actor, 'reason' => $reason, 'resume_at' => $resume]
                : ['paused_at' => $now, 'paused_by' => $actor, 'reason' => $reason, 'resume_at' => $resume, 'skipped_count' => 0, 'last_skipped_at' => null];
            // conditional on the generation read above: a concurrent change makes the update fail instead of mixing
            $updated = $this->connection->update(self::TABLE, $values, ['scope_key' => $key, 'paused_at' => $current->pausedAt], $types);
            if (1 !== (int) $updated) {
                throw new ConcurrentPauseChange('The pause was changed concurrently.');
            }

            return $active ? 'updated' : 'renewed';
        } finally {
            unset($this->cache[$schedule]);
        }
    }

    /**
     * Removes exactly the own scope; true when a row was removed.
     */
    public function resume(string $schedule, ?string $task): bool
    {
        try {
            return 1 === (int) $this->connection->delete(self::TABLE, ['scope_key' => self::scopeKey($schedule, $task)]);
        } finally {
            unset($this->cache[$schedule]);
        }
    }

    /**
     * Every stored pause row (bounded by the number of configured scopes; for lists and orphan detection).
     *
     * @return list<PauseRow>
     */
    public function all(int $limit = 1000): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' ORDER BY schedule_name, task_id LIMIT '.max(1, $limit));

        return array_map(fn (array $row): PauseRow => PauseRow::fromRow($row, $this->connection), $rows);
    }

    /**
     * Read state of a schedule for diagnostics: cached state, the last failure class and the breaker state of the
     * scheduler step.
     *
     * @return array{cached: bool, last_failure: ?string, breaker: ?string}
     */
    public function readState(string $schedule): array
    {
        return ['cached' => isset($this->cache[$schedule]), 'last_failure' => $this->failures[$schedule] ?? null, 'breaker' => $this->breaker?->state()];
    }

    /**
     * @return array{0: ?array<string, PauseRow>, 1: string}
     */
    private function rows(string $schedule): array
    {
        $cached = $this->cache[$schedule] ?? null;
        // the age of the process cache on the monotonic clock: a system clock change neither extends nor ends it; the
        // pause times themselves stay UTC
        if (null !== $cached && ($this->clock)() - $cached['at'] < $this->cacheTtl * 1_000_000_000) {
            return [$cached['rows'], self::SOURCE_CACHE];
        }
        if (null !== $this->breaker && !$this->breaker->allowsAttempt()) {
            // open breaker: no database attempt, the last known state or the initial strategy applies; bounded
            // operational impact of a longer outage [tech-decisions/TD-022]
            return null !== $cached ? [$cached['rows'], self::SOURCE_LAST_KNOWN] : [null, self::SOURCE_INITIAL_UNKNOWN];
        }
        try {
            $rows = [];
            foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' WHERE schedule_name = ?', [$schedule]) as $row) {
                $pause = PauseRow::fromRow($row, $this->connection);
                $rows[$pause->scopeKey] = $pause;
            }
            $this->breaker?->success();
            $this->cache[$schedule] = ['at' => ($this->clock)(), 'rows' => $rows];
            unset($this->failures[$schedule]);

            return [$rows, self::SOURCE_FRESH];
        } catch (\Throwable $e) {
            $this->breaker?->failure();
            $this->failures[$schedule] = $e::class;
            $this->fail('read', $e);

            // the last known state applies (its expiry is evaluated on read); never refreshed by a failed read
            return null !== $cached ? [$cached['rows'], self::SOURCE_LAST_KNOWN] : [null, self::SOURCE_INITIAL_UNKNOWN];
        }
    }

    private static function reason(?string $reason): ?string
    {
        if (null === $reason) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', mb_scrub($reason, 'UTF-8')));

        return '' === $clean ? null : mb_substr($clean, 0, self::MAX_REASON);
    }

    private function fail(string $operation, \Throwable $e): void
    {
        if (null !== $this->logger && null !== ($suppressed = $this->throttle->admit('pause_'.$operation.'_'.$e::class))) {
            $this->logger->warning('Messenger Insight schedule pause store unavailable ({operation}): {error_class}; the last known state applies.', ['operation' => $operation, 'error_class' => $e::class, 'suppressed' => $suppressed]);
        }
    }
}
