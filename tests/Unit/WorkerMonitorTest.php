<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Cooldown\CooldownStatus;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRateLimitedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Event\WorkerTransportCoolingDownEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;
use Vivace\MessengerInsightBundle\Tracking\WorkerIdentity;
use Vivace\MessengerInsightBundle\Worker\DeliveryOutcome;
use Vivace\MessengerInsightBundle\Worker\WorkerActivity;
use Vivace\MessengerInsightBundle\Worker\WorkerFreshness;
use Vivace\MessengerInsightBundle\Worker\WorkerMonitor;
use Vivace\MessengerInsightBundle\Worker\WorkerRegistry;
use Vivace\MessengerInsightBundle\Worker\WorkerView;

/**
 * WorkerMonitor and the completion categories:
 * lifecycle from native events, immediate and throttled writes, counters with the invariant
 * received = completions + active, cooldown and rate limit per transport, fail-open on registry failures.
 *
 * Proves [test-plan/TM-42, TM-44, TM-104]
 */
final class WorkerMonitorTest extends TestCase
{
    private string $dir;
    private ArrayAdapter $pool;
    private WorkerRegistry $registry;
    private Worker $worker;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mi_test_monitor_'.bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->dir);
        $this->pool = new ArrayAdapter();
        $this->registry = new WorkerRegistry($this->pool, new InsightLocks(new LockFactory(new FlockStore($this->dir)), 'test'), 60, 1800);
        $this->worker = new Worker(['async' => new InMemoryTransport(), 'other' => new InMemoryTransport()], new MessageBus());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testLifecycleWritesAndCounters(): void
    {
        $monitor = $this->monitor(update: 1);
        $monitor->onStarted(new WorkerStartedEvent($this->worker));
        self::assertSame(1, $monitor->writes, 'registration written immediately');
        $view = $this->only();
        self::assertSame(WorkerActivity::Idle, $view->activity);
        self::assertSame(['async', 'other'], $view->transports);
        self::assertNull($view->concurrency, 'not observable: unknown, never 0');

        $received = $this->receive($monitor, new \stdClass(), 'async');
        self::assertSame(2, $monitor->writes, 'idle → busy immediately');
        self::assertSame(WorkerActivity::Busy, $this->only()->activity);
        self::assertNull($this->only()->activeDeliveries[0]['message_class'], 'untracked: no class');
        $monitor->onHandled(new WorkerMessageHandledEvent($received, 'async'));
        self::assertSame(2, $monitor->writes, 'a completion is collected, not written immediately');
        $second = $this->receive($monitor, new \stdClass(), 'async');
        self::assertSame(2, $monitor->writes, 'busy was written last: no immediate write');
        $monitor->onFailed(new WorkerMessageFailedEvent($second, 'async', new \RuntimeException('x')));
        usleep(1_050_000);
        $monitor->onRunning(new WorkerRunningEvent($this->worker, true));
        self::assertSame(3, $monitor->writes, 'collected changes written at the next native event after the update interval');
        $view = $this->only();
        self::assertSame(WorkerActivity::Idle, $view->activity);
        self::assertSame(2, $view->counters['received']);
        self::assertSame(1, $view->counters['untracked_handled']);
        self::assertSame(1, $view->counters['untracked_failed']);
        self::assertSame($view->counters['received'], array_sum(array_intersect_key($view->counters, array_flip(DeliveryOutcome::categories()))) + $view->activeCount, 'received = completions + active');

        $monitor->onStopped(new WorkerStoppedEvent($this->worker));
        $list = $this->registry->list();
        self::assertSame([], $list->workers, 'regular stop: entry and index removed');
        self::assertSame([], $list->missingIds);
    }

    public function testHeartbeatWithoutChangesOnlyAfterTheHeartbeatInterval(): void
    {
        $monitor = $this->monitor(heartbeat: 1, update: 1);
        $monitor->onStarted(new WorkerStartedEvent($this->worker));
        $monitor->onRunning(new WorkerRunningEvent($this->worker, true));
        self::assertSame(1, $monitor->writes);
        usleep(1_050_000);
        $monitor->onRunning(new WorkerRunningEvent($this->worker, true));
        self::assertSame(2, $monitor->writes, 'heartbeat from the native running event only');
    }

    public function testCooldownAndRateLimitPerTransport(): void
    {
        $monitor = $this->monitor(update: 1);
        $monitor->onStarted(new WorkerStartedEvent($this->worker));
        $end = new \DateTimeImmutable('+30 seconds');
        $monitor->onCoolingDown(new WorkerTransportCoolingDownEvent('async', CooldownStatus::until($end)));
        $monitor->onCoolingDown(new WorkerTransportCoolingDownEvent('other', CooldownStatus::indefinite()));
        $monitor->onRateLimited(new WorkerRateLimitedEvent(new NoLimiter(), 'other'));
        $monitor->onRateLimited(new WorkerRateLimitedEvent(new NoLimiter(), 'other'));
        usleep(1_050_000);
        $monitor->onRunning(new WorkerRunningEvent($this->worker, true));
        $view = $this->only();
        self::assertSame((int) $end->format('Uv'), $view->cooldowns['async']['expected_end_ms'], 'expected end derived from the native status');
        self::assertNull($view->cooldowns['other']['expected_end_ms'], 'indefinite: no invented end');
        self::assertFalse($view->cooldowns['async']['expected_end_passed']);
        self::assertSame(2, $view->rateLimits['other']['count']);
        self::assertArrayNotHasKey('async', $view->rateLimits, 'transport states are not mixed');
        $received = $this->receive($monitor, new \stdClass(), 'async'); // the actual next receive ends the cooldown
        $view = $this->only();
        self::assertArrayNotHasKey('async', $view->cooldowns);
        self::assertArrayHasKey('other', $view->cooldowns, 'the other transport still cools down');
        $monitor->onHandled(new WorkerMessageHandledEvent($received, 'async'));
    }

    public function testConsoleInputAndTheNativeFailedRetryCommand(): void
    {
        $monitor = $this->monitor();
        $definition = new InputDefinition([new InputOption('concurrency', null, InputOption::VALUE_REQUIRED), new InputOption('queues', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY)]);
        $monitor->onConsoleCommand(new ConsoleCommandEvent(new Command('messenger:consume'), new ArrayInput(['--concurrency' => '4', '--queues' => ['high']], $definition), new NullOutput()));
        $monitor->onStarted(new WorkerStartedEvent($this->worker));
        self::assertSame(4, $this->only()->concurrency);
        self::assertSame(['high'], $this->only()->queues);
        $monitor->onStopped(new WorkerStoppedEvent($this->worker));

        $retry = $this->monitor();
        $retry->onConsoleCommand(new ConsoleCommandEvent(new Command('messenger:failed:retry'), new ArrayInput([]), new NullOutput()));
        $retry->onStarted(new WorkerStartedEvent($this->worker));
        self::assertSame(0, $retry->writes, 'a manual native retry is no consumer: no registry entry');
    }

    public function testRefusedHandlingAndUnknownCompletionsKeepTheInvariant(): void
    {
        $monitor = $this->monitor(update: 1);
        $monitor->onStarted(new WorkerStartedEvent($this->worker));
        $event = new WorkerMessageReceivedEvent(new Envelope(new \stdClass()), 'async');
        $event->shouldHandle(false);
        $monitor->onReceived($event);
        $monitor->onHandled(new WorkerMessageHandledEvent(new Envelope(new \stdClass()), 'async')); // never received here
        usleep(1_050_000);
        $monitor->onRunning(new WorkerRunningEvent($this->worker, true));
        $view = $this->only();
        self::assertSame(1, $view->counters['received']);
        self::assertSame(1, $view->counters['not_handled']);
        self::assertSame(0, $view->activeCount);
    }

    public function testRegistryFailuresNeverReachTheWorker(): void
    {
        $failing = $this->createStub(CacheItemPoolInterface::class);
        $failing->method('getItem')->willThrowException(new \RuntimeException('cache down'));
        $monitor = new WorkerMonitor(new WorkerRegistry($failing, new InsightLocks(null, 'test')), new WorkerIdentity());
        $monitor->onStarted(new WorkerStartedEvent($this->worker));
        $received = $this->receive($monitor, new \stdClass(), 'async');
        $monitor->onHandled(new WorkerMessageHandledEvent($received, 'async'));
        $monitor->onStopped(new WorkerStoppedEvent($this->worker));
        self::assertGreaterThanOrEqual(2, $monitor->writeFailures, 'failures counted, nothing thrown (fail-open)');
    }

    /**
     * @return iterable<string, array{0: Envelope, 1: string, 2: string}>
     */
    public static function outcomes(): iterable
    {
        $decision = new TrackingDecision(true, false, false, false);
        $delivery = static function (array $flags) use ($decision): DeliveryContext {
            $context = new DeliveryContext('d', 'async', 1, null, 1, $decision);
            foreach ($flags as $flag => $value) {
                $context->{$flag} = $value;
            }

            return $context;
        };
        $tracked = static fn (array $flags): Envelope => new Envelope(new \stdClass(), [new ReceivedStamp('async'), new DeliveryStamp($delivery($flags))]);
        yield 'relay forwarded' => [new Envelope(new \stdClass(), [new ReceivedStamp('outbox'), new OutboxStamp('async')]), 'handled', 'relay_forwarded'];
        yield 'relay failed' => [new Envelope(new \stdClass(), [new ReceivedStamp('outbox'), new OutboxStamp('async')]), 'retrying', 'relay_failed'];
        yield 'own outbox stamp is no relay' => [new Envelope(new \stdClass(), [new ReceivedStamp('async'), new OutboxStamp('async')]), 'handled', 'untracked_handled'];
        yield 'untracked' => [new Envelope(new \stdClass(), [new ReceivedStamp('async')]), 'failed', 'untracked_failed'];
        yield 'tracked with handler' => [$tracked(['handlerStarted' => true]), 'retrying', 'tracked_retrying'];
        yield 'inbox skip' => [$tracked(['inboxDuplicate' => true]), 'handled', 'inbox_skipped'];
        yield 'missing report without proof' => [$tracked(['reportMissing' => true]), 'handled', 'unclassified_handled'];
        yield 'missing report, failed' => [$tracked(['reportMissing' => true]), 'failed', 'unclassified_failed'];
        yield 'positive no-handler decision' => [$tracked(['reportMissing' => true, 'noHandler' => true]), 'failed', 'failed_before_handler'];
        yield 'handlerless success (allow_no_handlers)' => [$tracked(['reportApplied' => true]), 'handled', 'completed_without_handler'];
        yield 'failure before the handler' => [$tracked([]), 'retrying', 'failed_before_handler'];
    }

    #[DataProvider('outcomes')]
    public function testCompletionCategories(Envelope $envelope, string $outcome, string $category): void
    {
        \assert(\in_array($outcome, [DeliveryOutcome::HANDLED, DeliveryOutcome::RETRYING, DeliveryOutcome::FAILED], true));
        self::assertSame($category, DeliveryOutcome::classify($envelope, $outcome));
    }

    public function testWorkerViewReadsDefensively(): void
    {
        $now = Time::nowMs();
        $base = ['v' => 1, 'id' => 'w', 'host' => 'h', 'pid' => 1, 'started_at_ms' => $now - 10_000];
        self::assertNull(WorkerView::fromSnapshot(['v' => 2] + $base + ['last_seen_at_ms' => $now], $now, 60, 1800), 'unknown version');
        self::assertSame(WorkerFreshness::Stale, WorkerView::fromSnapshot($base + ['last_seen_at_ms' => $now - 61_000], $now, 60, 1800)?->freshness);
        self::assertSame(WorkerFreshness::Unknown, WorkerView::fromSnapshot($base + ['last_seen_at_ms' => $now + 5_000], $now, 60, 1800)?->freshness, 'clock skew between hosts');
        $busy = WorkerView::fromSnapshot($base + ['last_seen_at_ms' => $now, 'active' => [['transport' => 'async', 'received_at_ms' => $now - 1_801_000, 'tracked' => false, 'message_class' => 'Secret\\Untracked']], 'concurrency' => 0, 'cooldowns' => ['async' => ['since_ms' => $now - 5000, 'expected_end_ms' => $now - 1]]], $now, 60, 1800);
        self::assertNotNull($busy);
        self::assertTrue($busy->possiblyStalled, 'known active delivery older than stalled_after');
        self::assertNull($busy->activeDeliveries[0]['message_class'], 'never a class of an untracked delivery');
        self::assertNull($busy->concurrency, '0 is unknown');
        self::assertTrue($busy->cooldowns['async']['expected_end_passed']);
        self::assertSame('worker', $busy->role());
    }

    private function monitor(int $heartbeat = 15, int $update = 2): WorkerMonitor
    {
        return new WorkerMonitor($this->registry, new WorkerIdentity(), null, '1.0', $heartbeat, $update, 600, 86400);
    }

    private function receive(WorkerMonitor $monitor, object $message, string $transport): Envelope
    {
        $event = new WorkerMessageReceivedEvent(new Envelope($message), $transport);
        $monitor->onReceived($event);

        return $event->getEnvelope()->with(new ReceivedStamp($transport));
    }

    private function only(): WorkerView
    {
        $list = $this->registry->list();
        self::assertCount(1, $list->workers);

        return $list->workers[0];
    }
}
