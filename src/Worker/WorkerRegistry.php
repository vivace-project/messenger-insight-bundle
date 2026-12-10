<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockUnavailable;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Worker registry in the cache only, no database lifecycle.
 *
 *  - One entry per worker with exactly one writer (its receiving process), TTL from the writer (idle_ttl/busy_ttl).
 *  - The index of registered worker ids changes only under Symfony Lock (start, stop, repair, cleanup); no unprotected
 *    fallback write. The cleanup runs under the same lock and removes only ids whose entry is missing at that moment,
 *    so a worker that registers again in parallel is never lost.
 *  - A failed index change marks the registry incomplete: the marker holds the affected worker ids with the time
 *    until their entry may still exist unindexed (its TTL); it is refreshed by every further failed attempt of that
 *    worker and cleared for a worker once it indexed itself again. The marker is written without the lock (the lock
 *    is usually what failed); a lost concurrent marker update is restored by the next failed attempt of that worker.
 *  - Readers distinguish ok, incomplete, index_missing and unavailable; ok is no guarantee of completeness.
 *
 * Filesystem pools and Flock/Semaphore lock stores are single-host only; several hosts need a shared cache and lock
 * store (and the same cache namespace, framework.cache.prefix_seed).
 */
final class WorkerRegistry
{
    public const int DEFAULT_LIST_LIMIT = 200;
    public const int MAX_LIST_LIMIT = 500;
    private const string INDEX = 'index';
    private const string MARKER = 'incomplete';
    private const float INDEX_LOCK_BUDGET = 1.0;
    private const float INDEX_LOCK_TTL = 10.0;

    public function __construct(
        private readonly ?CacheItemPoolInterface $pool,
        private readonly InsightLocks $locks,
        private readonly int $staleAfter = 60,
        private readonly int $stalledAfter = 1800,
    ) {
    }

    public function list(int $limit = self::DEFAULT_LIST_LIMIT): WorkerList
    {
        if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
            throw new \InvalidArgumentException(\sprintf('The worker list limit must be between 1 and %d.', self::MAX_LIST_LIMIT));
        }
        $now = Time::nowMs();
        if (null === $this->pool) {
            return new WorkerList(RegistryState::Unavailable, [], [], false, $now);
        }
        try {
            $index = $this->pool->getItem(self::INDEX);
            $ids = $index->isHit() ? self::ids($index->get()) : null;
        } catch (\Throwable) {
            return new WorkerList(RegistryState::Unavailable, [], [], false, $now);
        }
        if (null === $ids) {
            return new WorkerList(RegistryState::IndexMissing, [], [], false, $now);
        }
        $state = RegistryState::Ok;
        try {
            if ([] !== self::activeMarker($this->pool->getItem(self::MARKER)->get(), $now)) {
                $state = RegistryState::Incomplete;
            }
        } catch (\Throwable) {
            $state = RegistryState::Incomplete; // completeness cannot be confirmed
        }
        $truncated = \count($ids) > $limit;
        $ids = \array_slice($ids, 0, $limit);
        $workers = [];
        $missing = [];
        try {
            $items = $this->pool->getItems(array_map(self::key(...), $ids));
            foreach ($items as $item) {
                if (!$item instanceof CacheItemInterface) {
                    continue;
                }
                $id = substr($item->getKey(), 2);
                $value = $item->isHit() ? $item->get() : null;
                $view = \is_array($value) ? WorkerView::fromSnapshot($value, $now, $this->staleAfter, $this->stalledAfter) : null;
                if (null === $view || $view->id !== $id) {
                    $missing[] = $id;
                    continue;
                }
                $workers[] = $view;
            }
        } catch (\Throwable) {
            return new WorkerList(RegistryState::Unavailable, [], [], false, $now);
        }
        usort($workers, static fn (WorkerView $a, WorkerView $b): int => [$a->host, $a->startedAtMs, $a->id] <=> [$b->host, $b->startedAtMs, $b->id]);

        return new WorkerList($state, $workers, $missing, $truncated, $now);
    }

    /**
     * Writes the entry of one worker (only its own receiving process writes it).
     *
     * @param array<string, mixed> $snapshot
     *
     * @internal
     */
    public function save(array $snapshot, int $ttl): bool
    {
        $id = $snapshot['id'] ?? null;
        if (null === $this->pool || !\is_string($id)) {
            return false;
        }
        try {
            $item = $this->pool->getItem(self::key($id));
            $item->set($snapshot);
            $item->expiresAfter(max(1, $ttl));

            return $this->pool->save($item);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @internal
     */
    public function delete(string $id): bool
    {
        try {
            return null !== $this->pool && $this->pool->deleteItem(self::key($id));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the index lists $id; null when the index cannot be read.
     *
     * @internal
     */
    public function indexContains(string $id): ?bool
    {
        if (null === $this->pool) {
            return null;
        }
        try {
            $index = $this->pool->getItem(self::INDEX);
            $ids = $index->isHit() ? self::ids($index->get()) : null;

            return null !== $ids && \in_array($id, $ids, true);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Adds $id to the index under the lock (and cleans it up); on failure the registry is marked incomplete for the
     * lifetime of the unindexed entry ($entryTtl).
     *
     * @internal
     */
    public function index(string $id, int $entryTtl): bool
    {
        $done = $this->changeIndex(static function (array $ids) use ($id): array {
            return \in_array($id, $ids, true) ? $ids : [...$ids, $id];
        }, $id, true);
        if (!$done) {
            $this->markIncomplete($id, $entryTtl);
        }

        return $done;
    }

    /**
     * Removes $id from the index under the lock; on failure the dangling id stays (shown as missing entry and removed
     * by a later cleanup) and the registry is marked incomplete for $markerTtl seconds.
     *
     * @internal
     */
    public function unindex(string $id, int $markerTtl): bool
    {
        $done = $this->changeIndex(static fn (array $ids): array => array_values(array_diff($ids, [$id])), $id, false);
        if (!$done) {
            $this->markIncomplete($id, $markerTtl);
        }

        return $done;
    }

    /**
     * @param \Closure(list<string>): list<string> $change
     */
    private function changeIndex(\Closure $change, string $id, bool $clearMarker): bool
    {
        if (null === $this->pool) {
            return false;
        }
        try {
            $lock = $this->locks->acquire('workers.index', self::INDEX_LOCK_BUDGET, self::INDEX_LOCK_TTL);
        } catch (LockUnavailable) {
            return false; // no unprotected fallback write [tech-decisions/TD-041]
        }
        if (null === $lock) {
            return false;
        }
        try {
            $index = $this->pool->getItem(self::INDEX);
            $ids = ($index->isHit() ? self::ids($index->get()) : null) ?? [];
            // cleanup under the same lock: ids without entry at this moment (expired, stopped without unindex)
            $present = [];
            foreach ($this->pool->getItems(array_map(self::key(...), $ids)) as $item) {
                if ($item instanceof CacheItemInterface && $item->isHit()) {
                    $present[] = substr($item->getKey(), 2);
                }
            }
            $ids = $change(array_values(array_filter($ids, static fn (string $known): bool => $known === $id || \in_array($known, $present, true))));
            if (!$this->locks->confirm($lock)) {
                return false; // lease lost while reading: no write without the lock
            }
            $index->set(array_fill_keys($ids, true));
            if (!$this->pool->save($index)) {
                return false;
            }
            if ($clearMarker) {
                $this->clearMarker($id);
            }

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            $this->locks->release($lock);
        }
    }

    private function markIncomplete(string $id, int $ttl): void
    {
        if (null === $this->pool) {
            return;
        }
        try {
            $now = Time::nowMs();
            $item = $this->pool->getItem(self::MARKER);
            $marker = self::activeMarker($item->isHit() ? $item->get() : null, $now);
            $marker[$id] = max($marker[$id] ?? 0, $now + max(1, $ttl) * 1000);
            $item->set($marker);
            $item->expiresAfter((int) ceil((max($marker) - $now) / 1000));
            $this->pool->save($item);
        } catch (\Throwable) {
            // the registry stays unknown to readers only through index_missing/unavailable then
        }
    }

    private function clearMarker(string $id): void
    {
        \assert(null !== $this->pool);
        $now = Time::nowMs();
        $item = $this->pool->getItem(self::MARKER);
        if (!$item->isHit()) {
            return;
        }
        $marker = self::activeMarker($item->get(), $now);
        if (!isset($marker[$id])) {
            return;
        }
        unset($marker[$id]);
        if ([] === $marker) {
            $this->pool->deleteItem(self::MARKER);

            return;
        }
        $item->set($marker);
        $item->expiresAfter((int) ceil((max($marker) - $now) / 1000));
        $this->pool->save($item);
    }

    /**
     * @return array<string, int> worker id => until (Unix ms), only entries still in force
     */
    private static function activeMarker(mixed $value, int $now): array
    {
        $marker = [];
        foreach (\is_array($value) ? $value : [] as $id => $until) {
            if (\is_string($id) && \is_int($until) && $until > $now) {
                $marker[$id] = $until;
            }
        }

        return $marker;
    }

    /**
     * @return list<string>|null
     */
    private static function ids(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }
        $ids = [];
        foreach (array_keys($value) as $id) {
            if (\is_string($id) && '' !== $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function key(string $id): string
    {
        return 'w_'.$id;
    }
}
