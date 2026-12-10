<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Locking;

/**
 * Classification of the configured Symfony Lock store, derived from the store object.
 *
 *  - non-expiring single-host stores (FlockStore, SemaphoreStore): a held lock is never lost while the process lives;
 *    only for one host;
 *  - expiring stores (Redis, Memcached, PDO/DBAL, MongoDB, combined, unknown classes): a lock can be lost when its
 *    lease runs out during a blocking operation;
 *  - unsuitable: no store, a NullStore (no exclusion at all) or an InMemoryStore (only within one process).
 */
final readonly class LockStoreInfo
{
    public const string NONE = 'none';
    public const string UNSUITABLE = 'unsuitable';
    public const string LOCAL = 'local';
    public const string EXPIRING = 'expiring';
    public const string SHARED_NON_EXPIRING = 'shared_non_expiring';

    private const array LOCAL_STORES = [
        'Symfony\\Component\\Lock\\Store\\FlockStore',
        'Symfony\\Component\\Lock\\Store\\SemaphoreStore',
    ];
    private const array SHARED_NON_EXPIRING_STORES = [
        'Symfony\\Component\\Lock\\Store\\ZookeeperStore',
    ];
    private const array UNSUITABLE_STORES = [
        'Symfony\\Component\\Lock\\Store\\NullStore',
        'Symfony\\Component\\Lock\\Store\\InMemoryStore',
    ];

    /**
     * @param string  $kind  one of the constants
     * @param ?string $class short class name of the store (no DSN, no connection details)
     */
    public function __construct(
        public string $kind,
        public ?string $class,
    ) {
    }

    public static function of(?object $store): self
    {
        if (null === $store) {
            return new self(self::NONE, null);
        }
        $class = $store::class;
        $short = substr(strrchr('\\'.$class, '\\') ?: $class, 1);
        foreach ([self::UNSUITABLE => self::UNSUITABLE_STORES, self::LOCAL => self::LOCAL_STORES, self::SHARED_NON_EXPIRING => self::SHARED_NON_EXPIRING_STORES] as $kind => $classes) {
            // exact classes only: a subclass may change the expiry semantics
            if (\in_array($class, $classes, true)) {
                return new self($kind, $short);
            }
        }

        return new self(self::EXPIRING, $short); // unknown stores are treated as expiring (conservative)
    }

    public function usable(): bool
    {
        return self::NONE !== $this->kind && self::UNSUITABLE !== $this->kind;
    }

    public function expiring(): bool
    {
        return self::EXPIRING === $this->kind;
    }

    public function singleHost(): bool
    {
        return self::LOCAL === $this->kind;
    }
}
