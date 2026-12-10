<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MemoryLogger;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\SyncFailureProbe;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;
use Vivace\MessengerInsightBundle\Tracking\TrackingDiagnostics;
use Vivace\MessengerInsightBundle\Tracking\TrackingListener;
use Vivace\MessengerInsightBundle\Worker\WorkerMonitor;

/**
 * Tracking scenarios and combined faults that the other suites do not cover (a scenario matrix). Each test states trace, attempt, number of executions, outcome, nullable fields, the
 * business result and the remaining tracking context.
 */
final class ScenarioMatrixTest extends InsightTestCase
{
    public function testSecondBusIsTrackedWithItsBusName(): void
    {
        $this->bootApp();
        $this->bus('other')->dispatch(new SyncMessage('bus-other'));
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame('messenger.bus.other', $rows[0]['bus']);
        self::assertSame('sync', $rows[0]['execution_mode']);
        self::assertNull($rows[0]['transport'], 'direct synchronous execution: no transport');
        self::assertSame(0, $this->store()->activeFrames());
    }

    public function testReusedMessageObjectsAndEnvelopes(): void
    {
        $this->bootApp();
        $message = new SyncMessage('reused');
        $this->bus()->dispatch($message);
        $this->bus()->dispatch($message);
        $original = new Envelope(new SyncMessage('reused-envelope'));
        $returned = $this->bus()->dispatch($original);
        $this->bus()->dispatch($original);
        self::assertNotNull($returned->last(TraceStamp::class));
        $this->bus()->dispatch($returned); // already handled: the native middleware skips the handler
        $rows = $this->executions();
        self::assertCount(4, $rows, 'one execution per handler run; the handled envelope runs no handler and creates none');
        self::assertCount(4, array_unique(array_map(strval(...), self::col($rows, 'trace_id'))), 'every new dispatch its own trace');
        self::assertSame([1, 1, 1, 1], self::attempts($rows));
        self::assertSame(0, $this->store()->activeFrames());
    }

    public function testFailedRetryForwardingCreatesNoExecutionAndLeavesNoContext(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('fwd-retry', failTimes: 1));
        touch($this->stateDir().'/fault-retry-forwarding');
        self::assertSame('simulated retry forwarding failure', $this->consumeExpectingFailure(), 'the forwarding failure leaves the worker unchanged (native)');
        self::assertSame([], $this->executions(), 'late observation not reached: no execution for this attempt (observation limit)');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'native: neither acknowledged nor rejected, no retry copy');
        self::assertSame(0, $this->store()->activeFrames());
    }

    public function testFailedFailureForwardingCreatesNoExecutionForTheLastAttempt(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('fwd-failure', failTimes: 9));
        $this->consume(['async'], 2); // attempts 1 and 2: retrying
        touch($this->stateDir().'/fault-failure-forwarding');
        self::assertSame('simulated failure transport forwarding failure', $this->consumeExpectingFailure()); // attempt 3
        $rows = $this->executions();
        self::assertSame(['retrying', 'retrying'], self::col($rows, 'outcome'), 'no failed execution invented for the last attempt');
        self::assertSame([1, 2], self::attempts($rows));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'"), 'nothing in the failure transport');
        self::assertSame(0, $this->store()->activeFrames());
    }

    public function testListenerOrderRelativeToTheNativeRetryAndFailureListeners(): void
    {
        $this->bootApp();
        $dispatcher = $this->service('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $names = static function (array $listeners): array {
            $result = [];
            foreach ($listeners as $listener) {
                $target = \is_array($listener) ? $listener : [$listener, '__invoke'];
                $object = ($target[0] ?? null) instanceof \Closure ? (new \ReflectionFunction($target[0]))->getClosureThis() : ($target[0] ?? null);
                $method = $target[1] ?? null;
                $result[] = (\is_object($object) ? $object::class : (\is_string($object) ? $object : '?')).'::'.(\is_string($method) ? $method : '?');
            }

            return $result;
        };
        $failed = $names($dispatcher->getListeners(WorkerMessageFailedEvent::class));
        $position = static function (array $list, string $prefix): int {
            foreach ($list as $i => $name) {
                if (\is_string($name) && \is_int($i) && str_starts_with($name, $prefix)) {
                    return $i;
                }
            }
            self::fail('listener not registered: '.$prefix);
        };
        $early = $position($failed, TrackingListener::class.'::onFailedEarly');
        $retry = $position($failed, SendFailedMessageForRetryListener::class);
        $failure = $position($failed, SendFailedMessageToFailureTransportListener::class);
        $late = $position($failed, TrackingListener::class.'::onFailedLate');
        self::assertTrue($early < $retry && $retry < $failure && $failure < $late, 'early before retry, late after failure forwarding: '.implode(', ', $failed));
        $handled = $names($dispatcher->getListeners(WorkerMessageHandledEvent::class));
        // only the WorkerMonitor (Insight, reads the resolved delivery) runs after it
        $others = array_values(array_filter($handled, static fn (string $name): bool => !str_starts_with($name, WorkerMonitor::class)));
        self::assertSame(\count($others) - 1, $position($others, TrackingListener::class.'::onHandled'), 'handled observed after all other non-Insight listeners');
        self::assertSame(\count($handled) - 1, $position($handled, WorkerMonitor::class.'::onHandled'), 'worker counters after the outcome observation');
    }

    public function testContextCleanupAfterManyConsecutiveFailures(): void
    {
        $this->bootApp();
        for ($i = 1; $i <= 4; ++$i) {
            $this->bus()->dispatch(new AsyncMessage('consecutive-'.$i, failTimes: 9));
        }
        $this->bus()->dispatch(new AsyncMessage('consecutive-ok'));
        $this->consume(['async'], 13, 30);
        $rows = $this->executions();
        self::assertSame(['failed' => 4, 'handled' => 1, 'retrying' => 8], self::countValues(self::col($rows, 'outcome')));
        $store = $this->store();
        self::assertSame(0, $store->activeFrames());
        self::assertSame(0, $store->pendingDeferred());
        self::assertSame(0, $store->resetsWithLeftovers, 'the native service reset after each of the 13 deliveries found nothing left');
    }

    /**
     * The business exception instance reaches the caller unchanged, also when the journal is down and the logger
     * throws inside Insight's diagnostics.
     */
    public function testBusinessExceptionIdentityIsUnchangedByInsightFaults(): void
    {
        $this->bootApp();
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        touch($this->stateDir().'/logger-throws');
        SyncFailureProbe::$last = null;
        try {
            $this->bus()->dispatch(new SyncMessage('identity', fail: true));
            self::fail('expected the business failure');
        } catch (HandlerFailedException $e) {
            $wrapped = array_values($e->getWrappedExceptions());
            self::assertCount(1, $wrapped);
            self::assertSame(SyncFailureProbe::$last, $wrapped[0], 'exactly the instance the handler threw');
        }
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        self::assertSame(1, $recorder->journalDropped);
        $logger = $this->service('logger');
        \assert($logger instanceof MemoryLogger);
        self::assertGreaterThanOrEqual(1, $logger->thrown);
        self::assertSame(0, $this->store()->activeFrames());
    }

    /**
     * Insight never commits, rolls back, resets or closes a business connection, also not when the journal fails
     * inside an open business transaction with a savepoint level.
     */
    public function testInsightNeverTouchesTheBusinessTransaction(): void
    {
        $this->bootApp();
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution'); // journal down (before the business lock)
        $business = $this->businessConnection();
        $business->beginTransaction();
        $business->beginTransaction(); // nesting level 2 (savepoint)
        $business->insert('business_row', ['id' => 'outer-uncommitted']);
        $this->bus()->dispatch(new SyncMessage('in-savepoint'));
        try {
            $this->bus()->dispatch(new SyncMessage('in-savepoint-fails', fail: true));
        } catch (HandlerFailedException) {
        }
        self::assertTrue($business->isConnected());
        self::assertSame(2, $business->getTransactionNestingLevel(), 'transaction levels unchanged by Insight');
        self::assertTrue($business->isTransactionActive());
        $business->rollBack();
        $business->rollBack();
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM business_row WHERE id = 'outer-uncommitted'"), 'the application alone decided: rolled back');
        self::assertSame(0, $this->store()->activeFrames());
    }

    public function testEventListenerStartingANestedDispatch(): void
    {
        $this->bootApp();
        touch($this->stateDir().'/listener-dispatches');
        $this->bus()->dispatch(new SyncMessage('outer'));
        $rows = $this->executions();
        self::assertCount(2, $rows, 'outer execution and the execution dispatched by the event listener');
        self::assertSame(['handled', 'handled'], self::col($rows, 'outcome'));
        self::assertNotSame($rows[0]['trace_id'], $rows[1]['trace_id']);
        self::assertSame(0, $this->store()->activeFrames());
        $diagnostics = $this->service('vivace_messenger_insight.diagnostics');
        \assert($diagnostics instanceof TrackingDiagnostics);
        self::assertSame(0, $diagnostics->eventListenerFailures);
    }

    private function consumeExpectingFailure(): string
    {
        try {
            $this->consume(['async'], 1);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('the worker did not fail');
    }

    private function store(): ContextStore
    {
        $store = $this->service('vivace_messenger_insight.context_store');
        \assert($store instanceof ContextStore);

        return $store;
    }

    /**
     * @param list<mixed> $values
     *
     * @return array<string, int>
     */
    private static function countValues(array $values): array
    {
        $counts = array_count_values(array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '?', $values));
        ksort($counts);

        return $counts;
    }
}
