<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\FanOutMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\MultiHandlerMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\NoHandlerMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\UntrackedAsyncMessage;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;
use Vivace\MessengerInsightBundle\Tracking\TrackingDiagnostics;

/**
 * Sequential worker tracking with the native messenger:consume.
 *
 * Proves [test-plan/TM-01, TM-02, TM-03, TM-17, TM-102, TM-103]
 */
final class AsyncTrackingTest extends InsightTestCase
{
    public function testDispatchCreatesNoExecutionAndProcessingCreatesExactlyOne(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('a-1'));
        self::assertSame([], $this->executions(), 'a routed dispatch creates neither execution nor attempt');
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame('handled', $row['outcome']);
        self::assertSame(1, self::i($row, 'attempt'));
        self::assertSame('async', $row['execution_mode']);
        self::assertSame('async', $row['transport']);
        self::assertSame('messenger.bus.default', $row['bus']);
        self::assertSame(AsyncMessage::class, $row['message_class']);
        self::assertTrue(Uuid::isValid((string) self::s($row, 'trace_id')));
        self::assertTrue(Uuid::isValid((string) self::s($row, 'worker_id')));
        self::assertMatchesRegularExpression('/^[^:]+:\d+$/', (string) self::s($row, 'worker'), 'sequential worker label hostname:pid');
        self::assertNotNull($row['dispatched_at']);
        self::assertNotNull($row['queued_at']);
        self::assertNotNull($row['received_at']);
        self::assertNotNull($row['started_at']);
        self::assertGreaterThanOrEqual(0, self::i($row, 'wait_ms'));
        self::assertGreaterThanOrEqual(0, self::i($row, 'run_ms'));
        self::assertGreaterThan(0, self::i($row, 'memory_peak'));
        self::assertSame('test-1.0', $row['application_version']);
        self::assertCount(1, self::a($row, 'handlers'));
        self::assertSame('success', self::a(self::a($row, 'handlers'), 0)['status']);
        self::assertMatchesRegularExpression('/\.\d{3}$/', (string) self::s($row, 'finished_at'), 'millisecond precision stored');
        $store = $this->service('vivace_messenger_insight.context_store');
        \assert($store instanceof ContextStore);
        self::assertSame(0, $store->activeFrames(), 'no frame survives a finished message');
        self::assertSame(0, $store->pendingDeferred());
    }

    public function testRetriesOneToFourUnderOneTrace(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('retry-1', failTimes: 10));
        $this->consume(['async'], 3);
        $this->failedRetry();
        $rows = $this->executions();
        self::assertSame([1, 2, 3, 4], self::attempts($rows), 'regular sequence 1-4');
        // attempt 4 comes from the failure transport: its native retry strategy plans another retry, so the observed
        // outcome is "retrying" (retrying = Symfony planned a further automatic retry)
        self::assertSame(['retrying', 'retrying', 'failed', 'retrying'], self::col($rows, 'outcome'));
        self::assertCount(1, array_unique(self::col($rows, 'trace_id')), 'same trace for automatic and manual retries');
        self::assertSame(4, \count(array_unique(self::col($rows, 'execution_id'))));
        self::assertSame(\DomainException::class, $rows[0]['error_class']);
        self::assertNull($rows[3]['queued_at'], 'native failed retry without redispatch: queue times unknown');
        self::assertSame('async', $rows[3]['transport'], 'processing transport = native original receiver');
    }

    public function testRawExceptionAfterTheHandlersKeepsTheAttempt(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('raw-1', failTimes: 1, failure: 'after'));
        $this->consume(['async'], 2);
        $rows = $this->executions();
        self::assertSame([1, 2], self::attempts($rows), 'AttemptStamp preserved after a raw exception');
        self::assertSame(['retrying', 'handled'], self::col($rows, 'outcome'));
        self::assertSame('success', self::a(self::a($rows[0], 'handlers'), 0)['status'], 'handler succeeded although the execution failed');
        self::assertSame(\RuntimeException::class, $rows[0]['error_class']);
    }

    public function testMissingHandlerCreatesNoExecution(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new NoHandlerMessage('nh-1'));
        $this->consume(['async'], 3);
        self::assertSame([], $this->executions(), 'no execution and no attempt without handler start');
        $diagnostics = $this->service('vivace_messenger_insight.diagnostics');
        \assert($diagnostics instanceof TrackingDiagnostics);
        self::assertGreaterThanOrEqual(1, $diagnostics->noHandlerDeliveries, 'positive native no-handler decision observed');
    }

    /**
     * A message that cannot be decoded never reaches a handler: no execution, no attempt.
     */
    public function testUndecodableMessageCreatesNoExecution(): void
    {
        $this->bootApp();
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->businessConnection()->insert('messenger_messages', ['body' => 'O:8:"Missing\\X":0:{}', 'headers' => '[]', 'queue_name' => 'async', 'created_at' => $now, 'available_at' => $now]);
        self::assertSame(0, $this->consume(['async'], 1)->getStatusCode());
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'async'"), 'received and rejected by the native decoding failure handling');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_execution'), 'no execution before a handler start');
    }

    /**
     * An application middleware that fails before the handler leaves no execution and no attempt; the
     * next, successful processing is attempt 1 (after the native retry 2, since the attempt counts handler runs).
     */
    public function testMiddlewareFailureBeforeTheHandlerCreatesNoExecution(): void
    {
        $this->bootApp();
        $failures = $this->service(\Vivace\MessengerInsightBundle\Tests\TestApplication\Service\FailingMiddleware::class);
        \assert($failures instanceof \Vivace\MessengerInsightBundle\Tests\TestApplication\Service\FailingMiddleware);
        $failures->remaining = 1;
        $this->bus()->dispatch(new AsyncMessage('mw-1'));
        $this->consume(['async'], 2);
        $rows = $this->executions();
        self::assertCount(1, $rows, 'only the processing that reached the handler');
        self::assertSame('handled', self::s($rows[0], 'outcome'));
        self::assertSame(1, self::i($rows[0], 'attempt'), 'the failed delivery before the handler start is no attempt');
    }

    public function testMultipleHandlersFormOneExecution(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new MultiHandlerMessage('mh-1', secondFails: true));
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame('retrying', $rows[0]['outcome']);
        self::assertSame(['success', 'failed'], array_column(self::a($rows[0], 'handlers'), 'status'), 'one insert for all handlers');
        self::assertSame(\LogicException::class, $rows[0]['error_class']);
    }

    public function testFanOutBranchesCountIndependentlyUnderOneTrace(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new FanOutMessage('fo-1'));
        $this->consume(['async'], 1);
        $this->consume(['async_b'], 1);
        $rows = $this->executions();
        self::assertCount(2, $rows);
        self::assertSame([1, 1], self::attempts($rows));
        self::assertSame(['async', 'async_b'], self::col($rows, 'transport'));
        self::assertCount(1, array_unique(self::col($rows, 'trace_id')));
    }

    public function testUntrackedMessageIsProcessedWithoutJournal(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new UntrackedAsyncMessage('u-1'));
        $tester = $this->consume(['async'], 1);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame([], $this->executions());
    }

    public function testBusinessRollbackDoesNotPreventTheJournal(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('rb-1', failTimes: 1, writeBusinessRow: true));
        $this->consume(['async'], 2);
        $rows = $this->executions();
        self::assertSame(['retrying', 'handled'], self::col($rows, 'outcome'), 'journal written although the business transaction rolled back');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM business_row'), 'only the successful attempt committed');
    }

    private function failedRetry(): void
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:failed:retry'));
        $tester->execute(['--force' => true]);
    }
}
