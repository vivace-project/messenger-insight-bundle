<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Vivace\MessengerInsightBundle\Journal\LogThrottle;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;

/**
 * Shared snapshots of expensive read results with coordinated recomputation [tech-decisions/TD-100].
 *
 * The native stampede protection of the cache contracts is disabled in CLI SAPIs and does not coordinate several
 * processes or hosts. Here an expired or missing snapshot is computed by exactly one process holding a non-blocking
 * lock of the shared Insight lock store; the others receive the last valid snapshot as stale with its original
 * computed_at, or wait briefly for the new one, or receive "unavailable". On a cache failure nothing is shared, so only
 * the lock holder computes; on a lock store failure nobody computes. Keys are normalized and bound to the
 * installation and environment; snapshots hold no payloads and only plain JSON data (no objects are unserialized from
 * the cache). Over all keys at most SLOTS computations run at a time (many different filters at once): without a free
 * slot the request gets the last valid snapshot as stale or "unavailable" with the reason "busy".
 *
 * @internal
 */
final class SnapshotCache
{
    /** last valid snapshots are kept this many TTLs, at least one hour, then they are gone (bounded) */
    private const int STALE_FACTOR = 20;
    private const int MIN_STALE_SECONDS = 3600;
    private const float WAIT_SECONDS = 0.5;
    private const float LOCK_TTL = 120.0;
    /** shared computation slots over all snapshot keys (bounded parallel expensive queries) */
    public const int SLOTS = 4;

    private readonly LogThrottle $throttle;

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly InsightLocks $locks,
        private readonly string $context,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->throttle = new LogThrottle();
    }

    /**
     * @param array<array-key, mixed>             $key     normalized parts of the key (filter hash, zone, grouping ...)
     * @param \Closure(): array<array-key, mixed> $compute the expensive computation, plain data
     *
     * @return Snapshot<array<array-key, mixed>>
     */
    public function get(string $name, array $key, int $ttl, \Closure $compute): Snapshot
    {
        $id = 'mi_snapshot_'.hash('sha256', json_encode([$this->context, $name, $key], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        $stored = $this->read($id);
        $now = microtime(true);
        if (null !== $stored && $now - $stored['at'] < $ttl) {
            return new Snapshot(Snapshot::FRESH, $stored['value'], self::time($stored['at']));
        }
        try {
            $lock = $this->locks->acquire('snapshot.'.$id, 0.0, self::LOCK_TTL);
        } catch (\Throwable $e) {
            $this->log('lock', $e);

            return null === $stored ? Snapshot::empty(Snapshot::UNAVAILABLE, null, false, 'lock_unavailable') : new Snapshot(Snapshot::STALE, $stored['value'], self::time($stored['at']), false, 'lock_unavailable');
        }
        if (null === $lock) {
            // another process computes: the last valid snapshot, or wait briefly for the new one
            if (null !== $stored) {
                return new Snapshot(Snapshot::STALE, $stored['value'], self::time($stored['at']), false, 'computing');
            }
            $deadline = microtime(true) + self::WAIT_SECONDS;
            while (microtime(true) < $deadline) {
                usleep(50_000);
                $fresh = $this->read($id);
                if (null !== $fresh) {
                    return new Snapshot(Snapshot::FRESH, $fresh['value'], self::time($fresh['at']));
                }
            }

            return Snapshot::empty(Snapshot::UNAVAILABLE, null, false, 'computing');
        }
        $slot = null;
        try {
            $again = $this->read($id); // computed by another process between our read and the lock
            if (null !== $again && microtime(true) - $again['at'] < $ttl) {
                return new Snapshot(Snapshot::FRESH, $again['value'], self::time($again['at']));
            }
            // at most SLOTS expensive computations at a time over all keys (many different filters at once)
            $slot = $this->slot();
            if (null === $slot) {
                return null === $stored ? Snapshot::empty(Snapshot::UNAVAILABLE, null, false, 'busy') : new Snapshot(Snapshot::STALE, $stored['value'], self::time($stored['at']), false, 'busy');
            }
            $value = $compute();
            $at = microtime(true);
            $this->write($id, $value, $at, max($ttl * self::STALE_FACTOR, self::MIN_STALE_SECONDS));

            return new Snapshot(Snapshot::FRESH, $value, self::time($at), true);
        } catch (\Throwable $e) {
            $this->log('compute', $e);

            return null === $stored ? Snapshot::empty(Snapshot::UNAVAILABLE, null, false, 'query_failed') : new Snapshot(Snapshot::STALE, $stored['value'], self::time($stored['at']), false, 'query_failed');
        } finally {
            if (null !== $slot) {
                $this->locks->release($slot);
            }
            $this->locks->release($lock);
        }
    }

    /**
     * One of the SLOTS shared computation slots (non-blocking, starting at a random slot), or null when all are taken.
     */
    private function slot(): ?\Symfony\Component\Lock\LockInterface
    {
        $first = random_int(0, self::SLOTS - 1);
        for ($i = 0; $i < self::SLOTS; ++$i) {
            $lock = $this->locks->acquire('snapshot.slot.'.(($first + $i) % self::SLOTS), 0.0, self::LOCK_TTL);
            if (null !== $lock) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * @return array{value: array<array-key, mixed>, at: float}|null
     */
    private function read(string $id): ?array
    {
        try {
            $item = $this->pool->getItem($id);
            if (!$item->isHit()) {
                return null;
            }
            $raw = $item->get();
            $data = \is_string($raw) ? json_decode($raw, true, 64, \JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable $e) {
            $this->log('read', $e);

            return null;
        }
        $at = \is_array($data) ? ($data['at'] ?? null) : null;

        return \is_array($data) && (\is_float($at) || \is_int($at)) && \is_array($data['value'] ?? null) ? ['value' => $data['value'], 'at' => (float) $at] : null;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function write(string $id, array $value, float $at, int $lifetime): void
    {
        try {
            $item = $this->pool->getItem($id);
            $item->set(json_encode(['value' => $value, 'at' => $at], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
            $item->expiresAfter($lifetime);
            $this->pool->save($item);
        } catch (\Throwable $e) {
            $this->log('write', $e);
        }
    }

    private static function time(float $at): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $at), new \DateTimeZone('UTC')) ?: new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function log(string $operation, \Throwable $e): void
    {
        if (null !== $this->logger && null !== ($suppressed = $this->throttle->admit('snapshot_'.$operation.'_'.$e::class))) {
            $this->logger->warning('Messenger Insight snapshot cache: {operation} failed ({error_class}).', ['operation' => $operation, 'error_class' => $e::class, 'suppressed' => $suppressed]);
        }
    }
}
