<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use Symfony\Component\Process\Process;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\NoHandlerMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\UntrackedAsyncMessage;
use Vivace\MessengerInsightBundle\Worker\DeliveryOutcome;
use Vivace\MessengerInsightBundle\Worker\RegistryState;
use Vivace\MessengerInsightBundle\Worker\WorkerFreshness;
use Vivace\MessengerInsightBundle\Worker\WorkerList;
use Vivace\MessengerInsightBundle\Worker\WorkerRegistry;
use Vivace\MessengerInsightBundle\Worker\WorkerView;

/**
 * Worker runtime with real native worker processes (single host): one logical worker per receiving process under
 * process concurrency (executors get no entry), counters and
 * their invariant, handlerless success, regular stop versus SIGKILL, cooldown of several transports.
 *
 * Proves [test-plan/TM-41, TM-42, TM-43, TM-44, TM-104]
 */
final class WorkerRuntimeProcessTest extends InsightTestCase
{
    private const array FAST = ['heartbeat_interval' => 1, 'update_interval' => 1, 'stale_after' => 3, 'stalled_after' => 3600, 'idle_ttl' => 5, 'busy_ttl' => 86400];
    /** the test process reads the registry of the worker process: one filesystem pool directory for both (single host) */
    private const array SHARED_POOLS = ['framework' => ['cache' => ['directory' => '%mi_test.state_dir%/pools']]];

    public function testOneLogicalWorkerWithCountersUnderProcessConcurrency(): void
    {
        $this->bootApp([
            'insight' => ['workers' => self::FAST],
            'extensions' => self::SHARED_POOLS,
            'messenger' => ['buses' => ['messenger.bus.default' => ['default_middleware' => ['enabled' => true, 'allow_no_handlers' => true]]]],
        ]);
        for ($i = 1; $i <= 3; ++$i) {
            $this->bus()->dispatch(new AsyncMessage('ok-'.$i, sleepMs: 50));
        }
        $this->bus()->dispatch(new AsyncMessage('fail', failTimes: 9)); // 3 attempts, then the failure transport
        $this->bus()->dispatch(new UntrackedAsyncMessage('untracked'));
        $this->bus()->dispatch(new NoHandlerMessage('no-handler')); // allow_no_handlers: handlerless success
        $worker = $this->start(['messenger:consume', 'async', '--concurrency=2', '--time-limit=20', '--sleep=0.05']);
        $view = $this->awaitWorker(static fn (WorkerView $w): bool => 8 === ($w->counters['received'] ?? 0) && 0 === $w->activeCount);
        $list = $this->registry()->list();
        self::assertSame(RegistryState::Ok, $list->state);
        self::assertCount(1, $list->workers, 'executors of the native concurrency get no own entry');
        self::assertSame($worker->getPid(), $view->pid, 'logical worker = receiving process');
        self::assertSame(2, $view->concurrency, 'configured maximum from the native console input');
        self::assertSame(3, $view->counters['tracked_handled']);
        self::assertSame(2, $view->counters['tracked_retrying']);
        self::assertSame(1, $view->counters['tracked_failed']);
        self::assertSame(1, $view->counters['untracked_handled']);
        self::assertSame(1, $view->counters['completed_without_handler'], 'handlerless success under concurrency, reported through K2');
        self::assertSame(0, $view->counters['unclassified_handled'] + $view->counters['unclassified_retrying'] + $view->counters['unclassified_failed']);
        self::assertSame($view->counters['received'], array_sum(array_intersect_key($view->counters, array_flip(DeliveryOutcome::categories()))) + $view->activeCount, 'invariant on a completely observed path');
        $rows = array_values(array_filter($this->executions(), static fn (array $r): bool => 'async' === $r['execution_mode']));
        self::assertCount(6, $rows, 'journal executions: tracked handler executions only (no untracked, no handlerless)');
        self::assertSame([$view->id], array_values(array_unique(array_map(strval(...), self::col($rows, 'worker_id')))), 'executions carry the registry worker id');
        $worker->wait();
        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        $after = $this->registry()->list();
        self::assertSame([[], []], [$after->workers, $after->missingIds], 'regular stop: entry and index removed');
    }

    public function testAKilledWorkerTurnsStaleAndDisappearsWithItsTtl(): void
    {
        $this->bootApp(['insight' => ['workers' => self::FAST], 'extensions' => self::SHARED_POOLS]);
        $worker = $this->start(['messenger:consume', 'async', '--time-limit=60', '--sleep=0.05']);
        $view = $this->awaitWorker(static fn (WorkerView $w): bool => true);
        self::assertSame(WorkerFreshness::Fresh, $view->freshness);
        $worker->signal(\SIGKILL); // no WorkerStoppedEvent
        $worker->wait();
        usleep(3_500_000);
        $stale = $this->registry()->list();
        self::assertCount(1, $stale->workers, 'no death diagnosis: the entry stays');
        self::assertSame(WorkerFreshness::Stale, $stale->workers[0]->freshness);
        usleep(2_500_000);
        $gone = $this->registry()->list();
        self::assertSame([], $gone->workers, 'disappears with the idle TTL');
        self::assertSame([$view->id], $gone->missingIds, 'still referenced: "unknown (entry missing)" until the next cleanup');
    }

    public function testCooldownOfSeveralTransportsIsObservedPerTransport(): void
    {
        $cooldown = ['enabled' => true, 'failure_threshold' => 1, 'delay' => 1500, 'multiplier' => 1, 'max_delay' => 1500];
        $this->bootApp([
            'insight' => ['workers' => self::FAST],
            'extensions' => self::SHARED_POOLS,
            'messenger' => ['transports' => [
                'rec_a' => ['dsn' => 'mi-recording://rec_a?fail_get=1&deliver=1', 'cooldown_strategy' => $cooldown],
                'rec_b' => ['dsn' => 'mi-recording://rec_b?fail_get=100000', 'cooldown_strategy' => $cooldown],
            ]],
        ]);
        $worker = $this->start(['messenger:consume', 'rec_a', 'rec_b', '--time-limit=20', '--sleep=0.05']);
        $both = $this->awaitWorker(static fn (WorkerView $w): bool => isset($w->cooldowns['rec_a'], $w->cooldowns['rec_b']));
        self::assertNotNull($both->cooldowns['rec_a']['expected_end_ms'], 'expected end from the native status, marked as expectation');
        $view = $this->awaitWorker(static fn (WorkerView $w): bool => 1 === ($w->counters['received'] ?? 0) && !isset($w->cooldowns['rec_a']));
        self::assertArrayHasKey('rec_b', $view->cooldowns, 'the other transport still cools down: no mixed states');
        $worker->stop(1);
    }

    /**
     * @param list<string> $arguments
     */
    private function start(array $arguments): Process
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__).'/TestApplication/bin/console', ...$arguments], null, [
            'MI_TEST_KERNEL_OPTIONS' => json_encode(array_diff_key($this->options, ['no_schema' => true, 'keep_state' => true]), \JSON_THROW_ON_ERROR),
        ], null, 120);
        $process->start();

        return $process;
    }

    /**
     * @param \Closure(WorkerView): bool $condition
     */
    private function awaitWorker(\Closure $condition, float $timeout = 20.0): WorkerView
    {
        $deadline = microtime(true) + $timeout;
        $last = null;
        while (microtime(true) < $deadline) {
            $last = $this->registry()->list();
            foreach ($last->workers as $worker) {
                if ($condition($worker)) {
                    return $worker;
                }
            }
            usleep(100_000);
        }
        self::fail('worker condition not reached: '.json_encode($last instanceof WorkerList ? $last->workers : null));
    }

    private function registry(): WorkerRegistry
    {
        $registry = $this->service('mi_test.worker_registry');
        \assert($registry instanceof WorkerRegistry);

        return $registry;
    }
}
