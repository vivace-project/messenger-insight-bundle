<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Locking;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Native Symfony Lock for Insight (registry index and administrative actions): one
 * installation namespace for all Insight locks, acquisition with a bounded budget (non-blocking attempts), ownership
 * confirmation through refresh before every further mutating step. Locks only exclude concurrent Insight operations;
 * native CLI commands, workers and external tools do not take part.
 *
 * @internal
 */
final class InsightLocks
{
    private ?LockStoreInfo $storeInfo = null;

    public function __construct(
        private readonly ?LockFactory $factory,
        private readonly string $namespace,
        private readonly float $lease = 30.0,
    ) {
    }

    public function lease(): float
    {
        return $this->lease;
    }

    public function storeInfo(): LockStoreInfo
    {
        if (null !== $this->storeInfo) {
            return $this->storeInfo;
        }
        if (null === $this->factory) {
            return $this->storeInfo = LockStoreInfo::of(null);
        }
        try {
            // internal structure of the native LockFactory, validated defensively [tech-decisions/TD-047]: unknown →
            // expiring
            $store = (new \ReflectionProperty(LockFactory::class, 'store'))->getValue($this->factory);

            return $this->storeInfo = \is_object($store) ? LockStoreInfo::of($store) : new LockStoreInfo(LockStoreInfo::EXPIRING, null);
        } catch (\Throwable) {
            return $this->storeInfo = new LockStoreInfo(LockStoreInfo::EXPIRING, null);
        }
    }

    /**
     * Acquires the lock of $resource within $budget seconds; null when another owner holds it for the whole budget.
     *
     * @throws LockUnavailable when no usable store is configured or the store fails
     */
    public function acquire(string $resource, float $budget, ?float $ttl = null): ?LockInterface
    {
        if (null === $this->factory || !$this->storeInfo()->usable()) {
            throw new LockUnavailable('No usable lock store.');
        }
        try {
            $lock = $this->factory->createLock($this->key($resource), $ttl ?? $this->lease, true);
        } catch (\Throwable $e) {
            throw new LockUnavailable('The lock could not be created.', 0, $e);
        }
        $deadline = hrtime(true) + (int) round(max(0.0, $budget) * 1_000_000_000);
        while (true) {
            try {
                if ($lock->acquire(false)) {
                    return $lock;
                }
            } catch (LockConflictedException) {
                // held by another owner: try again within the budget
            } catch (\Throwable $e) {
                throw new LockUnavailable('The lock store failed.', 0, $e);
            }
            if (hrtime(true) >= $deadline) {
                return null;
            }
            usleep(10_000);
        }
    }

    /**
     * Renews the lease and confirms the ownership; false after a lost lock or a store failure [tech-decisions/TD-059].
     *
     * @phpstan-impure
     */
    public function confirm(LockInterface $lock): bool
    {
        try {
            $lock->refresh();

            return $lock->isAcquired() && !$lock->isExpired();
        } catch (\Throwable) {
            return false;
        }
    }

    public function release(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (\Throwable) {
            // an expiring store frees the lock with its lease; a local store with the process
        }
    }

    private function key(string $resource): string
    {
        return 'messenger_insight.'.$this->namespace.'.'.$resource;
    }
}
