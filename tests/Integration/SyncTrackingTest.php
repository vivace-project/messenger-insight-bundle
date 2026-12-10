<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ChildMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PlainSyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncTransportMessage;
use Vivace\MessengerInsightBundle\Tracking\SyncCompletion;

/**
 * Synchronous executions, SyncCompletion v2, sync://, kill-switch and auto_trace.
 *
 * Proves [test-plan/TM-01, TM-13, TM-103]
 */
final class SyncTrackingTest extends InsightTestCase
{
    public function testSynchronousTrackingIsOptIn(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new PlainSyncMessage('p-1'));
        self::assertSame([], $this->executions(), 'sync tracking off by default');
        $this->bus()->dispatch(new SyncMessage('s-1'));
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame('sync', $rows[0]['execution_mode']);
        self::assertNull($rows[0]['transport']);
        self::assertNull($rows[0]['received_at'], 'no artificial queue or worker values');
        self::assertNull($rows[0]['wait_ms']);
        self::assertNull($rows[0]['worker_id']);
    }

    public function testExceptionsPassThroughUnchanged(): void
    {
        $this->bootApp();
        try {
            $this->bus()->dispatch(new SyncMessage('s-fail', fail: true));
            self::fail('expected exception');
        } catch (HandlerFailedException $e) {
            self::assertSame('sync failure', $e->getPrevious()?->getMessage());
        }
        self::assertSame(['failed'], array_column($this->executions(), 'outcome'));
    }

    public function testNestedChildIsDeferredUntilTheEnclosingTransactionEnds(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new SyncMessage('parent-ok', dispatchChild: true));
        $rows = $this->executions();
        self::assertSame([SyncMessage::class, ChildMessage::class], self::col($rows, 'message_class'), 'deferred child is completed when the enclosing dispatch ends');
        self::assertSame(['handled', 'handled'], self::col($rows, 'outcome'));
        self::assertNotSame($rows[0]['trace_id'], $rows[1]['trace_id'], 'child messages get their own trace');
    }

    public function testProvisionalChildSuccessBecomesFailedWithTheEnclosingRollback(): void
    {
        $this->bootApp();
        try {
            $this->bus()->dispatch(new SyncMessage('parent-fail', fail: true, dispatchChild: true));
        } catch (HandlerFailedException) {
        }
        $rows = $this->executions();
        self::assertSame([SyncMessage::class, ChildMessage::class], self::col($rows, 'message_class'));
        self::assertSame(['failed', 'failed'], self::col($rows, 'outcome'), 'S1: the savepoint work of the child was rolled back with the parent');
        $child = $rows[1];
        self::assertNotNull($child['run_ms'], 'own run time frozen at the child\'s own end (S5)');
    }

    public function testSyncTransportRetriesKeepTheTrace(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new SyncTransportMessage('st-1', failTimes: 1));
        $rows = $this->executions();
        self::assertSame([1, 2], self::attempts($rows));
        self::assertSame(['retrying', 'handled'], self::col($rows, 'outcome'));
        self::assertSame(['sync', 'sync'], self::col($rows, 'transport'));
        self::assertSame(['sync', 'sync'], self::col($rows, 'execution_mode'), 'sync:// is stored as sync with transport');
        self::assertCount(1, array_unique(self::col($rows, 'trace_id')));
    }

    public function testDispatchInsideAnOpenApplicationTransactionIsRecordedBestEffort(): void
    {
        // explicit separate journal connection on the platform of the run (server: same isolated database, own session)
        $server = getenv('MI_TEST_DATABASE_URL');
        $this->bootApp(['journal_url' => \is_string($server) && '' !== $server ? $server : 'sqlite:///'.sys_get_temp_dir().'/mi-journal-'.bin2hex(random_bytes(4)).'.db']);
        $business = $this->businessConnection();
        $business->beginTransaction();
        $this->bus()->dispatch(new SyncMessage('in-tx'));
        $business->rollBack();
        $rows = $this->executions();
        self::assertCount(1, $rows, 'independent journal: persisted although the business transaction rolled back');
        $completion = $this->service('vivace_messenger_insight.sync_completion');
        \assert($completion instanceof SyncCompletion);
        self::assertSame(1, $completion->recordedWithOpenTransaction, 'outcome not final: counted');
    }

    /**
     * Envelopes stored while Insight was enabled (with Insight stamps) stay processable after
     * the kill switch; nothing is journaled.
     */
    public function testEnvelopesStoredWithInsightStayProcessableWhenDisabled(): void
    {
        $token = 'killswitch_stored_'.bin2hex(random_bytes(3));
        $this->bootApp(['token' => $token]);
        $envelope = $this->bus()->dispatch(new AsyncMessage('stored-1', writeBusinessRow: true));
        self::assertNotNull($envelope->last(TraceStamp::class), 'stored with Insight stamps');
        $this->bootApp(['token' => $token, 'keep_state' => true, 'no_schema' => true, 'insight' => ['enabled' => false]]);
        self::assertSame(0, $this->consume(['async'], 1)->getStatusCode());
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM business_row WHERE id = 'stored-1'"), 'processed');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'acknowledged, not rejected');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_execution'), 'no tracking while disabled');
    }

    public function testKillSwitchStopsTrackingButKeepsProcessing(): void
    {
        $this->bootApp(['insight' => ['enabled' => false]]);
        self::assertFalse($this->container()->has('vivace_messenger_insight.dispatch_middleware'));
        self::assertFalse($this->container()->has('vivace_messenger_insight.tracking_listener'));
        $envelope = $this->bus()->dispatch(new AsyncMessage('ks-1'));
        self::assertNull($envelope->last(TraceStamp::class), 'no Insight stamps are created');
        $this->bus()->dispatch(new SyncMessage('ks-2'));
        $this->consume(['async'], 1);
        self::assertSame([], $this->executions(), 'no tracking, no contexts');
    }

    public function testAutoTraceOffCreatesNoTraceStampButTrackingStaysOn(): void
    {
        $this->bootApp(['insight' => ['tracking' => ['auto_trace' => false]]]);
        $this->bus()->dispatch(new AsyncMessage('at-1', failTimes: 1));
        $transport = $this->service('messenger.transport.async');
        \assert($transport instanceof TransportInterface);
        foreach ($transport->get() as $queued) {
            self::assertNull($queued->last(TraceStamp::class), 'auto_trace only steers the automatic trace creation');
            $transport->reject($queued);
        }
        $this->bus()->dispatch(new AsyncMessage('at-2', failTimes: 1));
        $this->consume(['async'], 2);
        $rows = $this->executions();
        self::assertSame([1, 2], self::attempts($rows), 'tracking and attempts unaffected');
        self::assertCount(2, array_unique(self::col($rows, 'trace_id')), 'without a propagated TraceStamp every execution has its own trace');
    }
}
