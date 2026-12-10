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
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Worker\RegistryState;
use Vivace\MessengerInsightBundle\Worker\WorkerActivity;
use Vivace\MessengerInsightBundle\Worker\WorkerFreshness;
use Vivace\MessengerInsightBundle\Worker\WorkerRegistry;
use Vivace\MessengerInsightBundle\Worker\WorkerState;

/**
 * Worker registry: index only under the lock, no unprotected fallback write, reader states ok,
 * incomplete, index_missing and unavailable, marker semantics, cleanup under the lock, parallel registrations without
 * lost index updates (single host here).
 *
 * Proves [test-plan/TM-42]
 */
final class WorkerRegistryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mi_test_registry_'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testRegistrationListingAndRegularStop(): void
    {
        $registry = $this->registry($pool = new ArrayAdapter());
        self::assertSame(RegistryState::IndexMissing, $registry->list()->state, 'never created: unknown, not empty');
        self::assertTrue($registry->save(self::snapshot('w-1', 'host-b'), 600));
        self::assertTrue($registry->index('w-1', 600));
        self::assertTrue($registry->save(self::snapshot('w-2', 'host-a', active: 1), 86400));
        self::assertTrue($registry->index('w-2', 86400));
        $list = $registry->list();
        self::assertSame(RegistryState::Ok, $list->state);
        self::assertTrue($list->isKnownComplete());
        self::assertSame(['w-2', 'w-1'], array_map(static fn ($w): string => $w->id, $list->workers), 'sorted by host and start');
        self::assertSame(WorkerActivity::Busy, $list->workers[0]->activity);
        self::assertSame(WorkerActivity::Idle, $list->workers[1]->activity);
        self::assertSame(WorkerFreshness::Fresh, $list->workers[1]->freshness);
        self::assertTrue($registry->delete('w-1'));
        self::assertTrue($registry->unindex('w-1', 600));
        self::assertSame(['w-2'], array_map(static fn ($w): string => $w->id, $registry->list()->workers));
        self::assertSame([], $registry->list()->missingIds);
        self::assertSame(['w-2' => true], $pool->getItem('index')->get(), 'only the remaining id is indexed');
    }

    public function testMissingEntriesAreShownAndCleanedUpUnderTheLock(): void
    {
        $registry = $this->registry($pool = new ArrayAdapter());
        $registry->save(self::snapshot('w-1'), 600);
        $registry->index('w-1', 600);
        $registry->save(self::snapshot('w-2'), 600);
        $registry->index('w-2', 600);
        $pool->deleteItem('w_w-1'); // expired or crashed without stop
        $list = $registry->list();
        self::assertSame(RegistryState::Ok, $list->state);
        self::assertSame(['w-1'], $list->missingIds, 'referenced but missing: "unknown (entry missing)"');
        $registry->save(self::snapshot('w-3'), 600);
        $registry->index('w-3', 600); // the next index change cleans up under the lock
        self::assertSame([], $registry->list()->missingIds);
        self::assertSame(['w-2', 'w-3'], array_map(static fn ($w): string => $w->id, $registry->list()->workers));
    }

    public function testAFailedIndexChangeMarksTheRegistryIncompleteUntilTheWorkerRepairedIt(): void
    {
        $pool = new ArrayAdapter();
        $broken = new WorkerRegistry($pool, new InsightLocks(null, 'test')); // no lock store: no index write at all
        $broken->save(self::snapshot('w-1'), 600);
        self::assertFalse($broken->index('w-1', 600), 'no unprotected fallback write');
        self::assertFalse($pool->hasItem('index'), 'the index was not written without the lock');
        self::assertSame(RegistryState::IndexMissing, $broken->list()->state);
        $working = $this->registry($pool);
        $working->save(self::snapshot('w-2'), 600);
        self::assertTrue($working->index('w-2', 600));
        $list = $working->list();
        self::assertSame(RegistryState::Incomplete, $list->state, 'w-1 may run unindexed');
        self::assertSame(['w-2'], array_map(static fn ($w): string => $w->id, $list->workers));
        self::assertTrue($working->index('w-1', 600), 'heartbeat repair of w-1 under the lock');
        self::assertSame(RegistryState::Ok, $working->list()->state, 'the marker of w-1 is cleared by its own repair');
    }

    public function testTheMarkerExpiresWithTheLifetimeOfTheUnindexedEntry(): void
    {
        $pool = new ArrayAdapter();
        $working = $this->registry($pool);
        $working->save(self::snapshot('w-0'), 600);
        $working->index('w-0', 600);
        (new WorkerRegistry($pool, new InsightLocks(null, 'test')))->index('w-1', 1);
        self::assertSame(RegistryState::Incomplete, $working->list()->state);
        $marker = $pool->getItem('incomplete')->get();
        self::assertIsArray($marker);
        self::assertLessThanOrEqual(Time::nowMs() + 1000, $marker['w-1'], 'until = now + TTL of the entry');
        usleep(1_100_000);
        self::assertSame(RegistryState::Ok, $working->list()->state, 'the unindexed entry cannot exist any longer');
    }

    public function testUnreadableCacheIsUnavailableAndBrokenEntriesAreMissing(): void
    {
        $failing = $this->createStub(CacheItemPoolInterface::class);
        $failing->method('getItem')->willThrowException(new \RuntimeException('cache down'));
        self::assertSame(RegistryState::Unavailable, (new WorkerRegistry($failing, new InsightLocks(null, 'test')))->list()->state);
        self::assertSame(RegistryState::Unavailable, (new WorkerRegistry(null, new InsightLocks(null, 'test')))->list()->state);
        $registry = $this->registry($pool = new ArrayAdapter());
        $registry->save(self::snapshot('w-1'), 600);
        $registry->index('w-1', 600);
        $item = $pool->getItem('w_w-1');
        $item->set(['v' => 1, 'id' => 'w-1']); // structurally invalid
        $pool->save($item);
        self::assertSame(['w-1'], $registry->list()->missingIds);
        $this->expectException(\InvalidArgumentException::class);
        $registry->list(501);
    }

    public function testListLimitTruncates(): void
    {
        $registry = $this->registry(new ArrayAdapter());
        foreach (['a', 'b', 'c'] as $id) {
            $registry->save(self::snapshot($id), 600);
            $registry->index($id, 600);
        }
        $list = $registry->list(2);
        self::assertTrue($list->truncated);
        self::assertCount(2, $list->workers);
    }

    public function testParallelRegistrationsLoseNoIndexUpdate(): void
    {
        $cache = $this->dir.'/cache';
        $script = $this->dir.'/register.php';
        file_put_contents($script, '<?php require '.var_export(\dirname(__DIR__, 2).'/vendor/autoload.php', true).';
            $pool = new Symfony\Component\Cache\Adapter\FilesystemAdapter("reg", 0, '.var_export($cache, true).');
            $locks = new Vivace\MessengerInsightBundle\Locking\InsightLocks(new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore('.var_export($this->dir, true).')), "test");
            $registry = new Vivace\MessengerInsightBundle\Worker\WorkerRegistry($pool, $locks);
            for ($i = 0; $i < 15; ++$i) {
                $id = $argv[1]."-".$i;
                $registry->save(["v" => 1, "id" => $id, "host" => "h", "pid" => 1, "started_at_ms" => 1, "last_seen_at_ms" => 1], 600);
                if (!$registry->index($id, 600)) { fwrite(STDERR, "index failed ".$id); exit(1); }
            }');
        $processes = [];
        foreach (range(1, 6) as $n) {
            $processes[] = $process = new Process([\PHP_BINARY, $script, 'p'.$n]);
            $process->start();
        }
        foreach ($processes as $process) {
            $process->wait();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        }
        $index = (new FilesystemAdapter('reg', 0, $cache))->getItem('index')->get();
        self::assertIsArray($index);
        self::assertCount(90, $index, '6 processes x 15 registrations, none lost (read-modify-write under the lock)');
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(string $id, string $host = 'host', int $active = 0): array
    {
        $state = new WorkerState($id, $host, 42, Time::nowMs(), '1.0', ['async'], null, null);
        for ($i = 0; $i < $active; ++$i) {
            $state->received('k'.$i, 'async', Time::nowMs(), false, null);
        }

        return $state->snapshot(Time::nowMs(), ['errors' => 0, 'dropped' => 0, 'breaker_open' => false]);
    }

    private function registry(CacheItemPoolInterface $pool): WorkerRegistry
    {
        return new WorkerRegistry($pool, new InsightLocks(new LockFactory(new FlockStore($this->dir)), 'test'));
    }
}
