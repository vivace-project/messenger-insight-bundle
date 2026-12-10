<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Statistics\Kpis;
use Vivace\MessengerInsightBundle\Statistics\Measure;
use Vivace\MessengerInsightBundle\Statistics\Snapshot;
use Vivace\MessengerInsightBundle\Statistics\SnapshotCache;

/**
 * Snapshot cache: fresh within the TTL, stale with the original computed_at, unavailable instead of an implicit zero,
 * no computation without a usable lock store, computation under the lock without sharing on a cache failure, plain
 * JSON in the cache (a foreign object in the cache is ignored), key figure snapshots survive the round trip.
 *
 * Proves [test-plan/TM-68]
 */
final class SnapshotCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mi-snapshot-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testFreshStaleAndTheOriginalComputedAt(): void
    {
        $pool = new ArrayAdapter();
        $cache = new SnapshotCache($pool, $this->locks(), 'ctx');
        $calls = 0;
        $first = $cache->get('kpis', ['a'], 60, static function () use (&$calls): array {
            ++$calls;

            return ['n' => 1];
        });
        self::assertSame([Snapshot::FRESH, true, ['n' => 1]], [$first->state, $first->computedNow, $first->value]);
        $again = $cache->get('kpis', ['a'], 60, static function () use (&$calls): array {
            ++$calls;

            return ['n' => 2];
        });
        self::assertSame([Snapshot::FRESH, false, ['n' => 1], 1], [$again->state, $again->computedNow, $again->value, $calls], 'served from the cache');
        self::assertEquals($first->computedAt, $again->computedAt);

        $other = $cache->get('kpis', ['b'], 60, static fn (): array => ['n' => 3]);
        self::assertSame(['n' => 3], $other->value, 'normalized keys: another filter, another snapshot');

        // the computation fails: the last valid snapshot as stale, with its original time
        $failed = $cache->get('kpis', ['a'], 0, static fn (): array => throw new \RuntimeException('query timeout'));
        self::assertSame([Snapshot::STALE, 'query_failed', ['n' => 1]], [$failed->state, $failed->reason, $failed->value]);
        self::assertEquals($first->computedAt, $failed->computedAt);
        $none = $cache->get('kpis', ['new'], 60, static fn (): array => throw new \RuntimeException('query timeout'));
        self::assertSame([Snapshot::UNAVAILABLE, null, 'query_failed'], [$none->state, $none->value, $none->reason], 'no implicit zero');
    }

    public function testNoComputationWithoutAUsableLockStore(): void
    {
        $pool = new ArrayAdapter();
        $locked = new SnapshotCache($pool, $this->locks(), 'ctx');
        $locked->get('kpis', ['a'], 60, static fn (): array => ['n' => 1]);
        $unusable = new SnapshotCache($pool, new InsightLocks(new LockFactory(new InMemoryStore()), 'test'), 'ctx');
        $called = false;
        $stale = $unusable->get('kpis', ['a'], 0, static function () use (&$called): array {
            $called = true;

            return [];
        });
        self::assertSame([Snapshot::STALE, 'lock_unavailable', false], [$stale->state, $stale->reason, $called], 'no uncoordinated computation');
        $missing = $unusable->get('kpis', ['b'], 0, static fn (): array => ['n' => 2]);
        self::assertSame([Snapshot::UNAVAILABLE, 'lock_unavailable'], [$missing->state, $missing->reason]);
    }

    public function testAtMostAFixedNumberOfComputationsRunOverAllKeys(): void
    {
        $locks = $this->locks();
        $held = [];
        for ($i = 0; $i < SnapshotCache::SLOTS; ++$i) {
            $held[] = $locks->acquire('snapshot.slot.'.$i, 0.0, 120.0);
        }
        $cache = new SnapshotCache(new ArrayAdapter(), $this->locks(), 'ctx');
        $called = false;
        $busy = $cache->get('kpis', ['other filter'], 60, static function () use (&$called): array {
            $called = true;

            return [];
        });
        self::assertSame([Snapshot::UNAVAILABLE, 'busy', false], [$busy->state, $busy->reason, $called], 'all slots taken: no further computation');
        foreach ($held as $lock) {
            \assert(null !== $lock);
            $locks->release($lock);
        }
        self::assertSame([Snapshot::FRESH, true], [($s = $cache->get('kpis', ['other filter'], 60, static fn (): array => ['n' => 1]))->state, $s->computedNow]);
    }

    public function testACacheFailureComputesUnderTheLockWithoutSharing(): void
    {
        $failing = new class extends ArrayAdapter {
            public function getItem(mixed $key): CacheItem
            {
                throw new \RuntimeException('cache down');
            }
        };
        $cache = new SnapshotCache($failing, $this->locks(), 'ctx');
        $result = $cache->get('kpis', ['a'], 60, static fn (): array => ['n' => 1]);
        self::assertSame([Snapshot::FRESH, true, ['n' => 1]], [$result->state, $result->computedNow, $result->value]);
    }

    public function testOnlyPlainJsonIsReadFromTheCache(): void
    {
        $pool = new ArrayAdapter();
        $cache = new SnapshotCache($pool, $this->locks(), 'ctx');
        $cache->get('kpis', ['a'], 60, static fn (): array => ['n' => 1]);
        foreach ($pool->getValues() as $key => $value) {
            self::assertIsString($value);
            self::assertIsString(unserialize($value), 'stored as a JSON string');
            $item = $pool->getItem((string) $key);
            $item->set(new \ArrayObject(['value' => ['n' => 9], 'at' => microtime(true)]));
            $pool->save($item);
        }
        $result = $cache->get('kpis', ['a'], 60, static fn (): array => ['n' => 2]);
        self::assertSame(['n' => 2], $result->value, 'a foreign object in the cache is no snapshot');

        $kpis = new Kpis(2, 1, 4, 1, 0.5, new Measure(102.0, 300, 5), Measure::none(), new Measure(1.5, 3, 2), Measure::none());
        self::assertEquals($kpis, Kpis::fromArray(json_decode(json_encode($kpis->toArray(), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), true, 8, \JSON_THROW_ON_ERROR)));
    }

    private function locks(): InsightLocks
    {
        return new InsightLocks(new LockFactory(new FlockStore($this->dir)), 'test');
    }
}
