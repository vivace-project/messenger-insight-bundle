<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * An expiring lock store whose lease loss a test triggers deterministically. Process-local state:
 * "another owner" takes a key over when $loseAfterRefreshes refreshes of it have succeeded. Insight classifies it as an
 * expiring store (unknown class).
 */
final class ControllableLockStore implements PersistingStoreInterface
{
    /** @var array<string, string> key => owner token */
    public static array $owners = [];
    /** refresh calls that still succeed before the lock is lost (null: never lost) */
    public static ?int $loseAfterRefreshes = null;
    public static int $refreshes = 0;
    public static bool $failSave = false;
    /** a slow store: every refresh takes this long (time budget tests) */
    public static int $refreshDelayMicroseconds = 0;

    public static function reset(): void
    {
        self::$owners = [];
        self::$loseAfterRefreshes = null;
        self::$refreshes = 0;
        self::$failSave = false;
        self::$refreshDelayMicroseconds = 0;
    }

    public function save(Key $key): void
    {
        if (self::$failSave) {
            throw new \RuntimeException('simulated lock store failure');
        }
        $token = self::token($key);
        $owner = self::$owners[(string) $key] ?? null;
        if (null !== $owner && $owner !== $token) {
            throw new LockConflictedException();
        }
        self::$owners[(string) $key] = $token;
    }

    public function delete(Key $key): void
    {
        if ((self::$owners[(string) $key] ?? null) === self::token($key)) {
            unset(self::$owners[(string) $key]);
        }
    }

    public function exists(Key $key): bool
    {
        return (self::$owners[(string) $key] ?? null) === self::token($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        if (self::$refreshDelayMicroseconds > 0) {
            usleep(self::$refreshDelayMicroseconds);
        }
        if (null !== self::$loseAfterRefreshes && self::$refreshes >= self::$loseAfterRefreshes) {
            self::$owners[(string) $key] = 'another-owner'; // the lease ran out and another action took the lock
        }
        ++self::$refreshes;
        if ((self::$owners[(string) $key] ?? null) !== self::token($key)) {
            throw new LockConflictedException();
        }
    }

    private static function token(Key $key): string
    {
        if (!$key->hasState(self::class)) {
            $key->setState(self::class, bin2hex(random_bytes(8)));
        }
        $token = $key->getState(self::class);

        return \is_string($token) ? $token : '';
    }
}
