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
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\NullStore;
use Symfony\Component\Lock\Store\SemaphoreStore;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection as AmqpConnection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Vivace\MessengerInsightBundle\Action\ActionGuardMiddleware;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\SenderClassifier;
use Vivace\MessengerInsightBundle\Action\SenderGuard;
use Vivace\MessengerInsightBundle\Action\SenderRejected;
use Vivace\MessengerInsightBundle\Action\SynchronousHandlingRefused;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockStoreInfo;
use Vivace\MessengerInsightBundle\Locking\LockUnavailable;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;
use Vivace\MessengerInsightBundle\Stamp\ManualRetryStamp;
use Vivace\MessengerInsightBundle\Transport\Capability;
use Vivace\MessengerInsightBundle\Transport\MessageIds;

/**
 * Rules of the administrative actions that need no infrastructure: sender classification and guard, canonical ids, lock
 * store classification, audit detail bounds, context.
 */
final class ActionRulesTest extends TestCase
{
    public function testSenderClassification(): void
    {
        $classifier = new SenderClassifier(['declared']);
        $envelope = new Envelope(new \stdClass());
        $memory = new InMemoryTransport();
        $sync = new SyncTransport(new \Symfony\Component\Messenger\MessageBus());
        $amqp = new AmqpTransport(AmqpConnection::fromDsn('amqp://localhost/%2f/mi_test'));
        $confirmed = new AmqpTransport(AmqpConnection::fromDsn('amqp://localhost/%2f/mi_test', ['confirm_timeout' => '1']));
        $foreign = new class implements \Symfony\Component\Messenger\Transport\Sender\SenderInterface {
            public function send(Envelope $envelope): Envelope
            {
                return $envelope;
            }
        };
        self::assertSame('no_sender', $classifier->assess([], $envelope)['reason']);
        self::assertSame('sync_sender', $classifier->assess(['memory' => $memory, 'sync' => $sync], $envelope)['reason'], 'sync wins: a handler would run in the administrative process');
        self::assertSame('non_persistent_sender', $classifier->assess(['memory' => $memory], $envelope)['reason']);
        self::assertSame('unconfirmed_sender', $classifier->assess(['amqp' => $amqp], $envelope)['reason'], 'AMQP without publisher confirms: send not confirmed');
        self::assertTrue($classifier->assess(['amqp' => $confirmed], $envelope)['allowed']);
        self::assertSame('unclassified_sender', $classifier->assess(['foreign' => $foreign], $envelope)['reason']);
        $declared = $classifier->assess(['declared' => $foreign], $envelope);
        self::assertTrue($declared['allowed'], 'explicit application release (retry_declared_async_transports)');
        self::assertSame('declared', $declared['senders'][0]['kind']);
        // an OutboxSender is classified by the sender it actually uses: with RedeliveryStamp directly the target
        $outbox = new OutboxSender($confirmed, $memory, 'target', 'outbox');
        self::assertTrue($classifier->assess(['target' => $outbox], $envelope->with(new RedeliveryStamp(1)))['allowed']);
        self::assertSame('non_persistent_sender', $classifier->assess(['target' => $outbox], $envelope)['reason'], 'without retry: the outbox store decides');
    }

    public function testSenderGuardRefusesBeforeTheFirstSendAndIgnoresOtherDispatches(): void
    {
        $guard = new SenderGuard(new SenderClassifier());
        $memory = new InMemoryTransport();
        $plain = new SendMessageToTransportsEvent(new Envelope(new \stdClass()), ['memory' => $memory]);
        $guard->onSend($plain); // not an action dispatch: untouched
        $action = new SendMessageToTransportsEvent(new Envelope(new \stdClass(), [new ActionDispatchStamp('t1')]), ['memory' => $memory]);
        try {
            $guard->onSend($action);
            self::fail('unsafe sender list must be refused');
        } catch (SenderRejected $e) {
            self::assertSame('non_persistent_sender', $e->reason);
        }
        self::assertSame([], $memory->getSent(), 'no sender called');
        $taken = $guard->take('t1');
        self::assertNotNull($taken['observed']);
        self::assertFalse($taken['observed']['allowed']);
        self::assertNull($guard->take('t1')['observed'], 'taken once');
    }

    public function testGuardMiddlewareRefusesTheSynchronousHandlingOfAnActionDispatch(): void
    {
        $guard = new SenderGuard(new SenderClassifier());
        $middleware = new ActionGuardMiddleware($guard);
        $stack = new StackMiddleware();
        $passed = $middleware->handle(new Envelope(new \stdClass()), $stack);
        self::assertNull($passed->last(ActionDispatchStamp::class), 'other dispatches pass unchanged');
        try {
            $middleware->handle(new Envelope(new \stdClass(), [new ActionDispatchStamp('t2')]), $stack);
            self::fail('synchronous handling must be refused');
        } catch (SynchronousHandlingRefused) {
        }
        self::assertTrue($guard->take('t2')['synchronous_refused']);
    }

    public function testCanonicalIds(): void
    {
        self::assertTrue(MessageIds::isCanonical('doctrine', '7'));
        self::assertTrue(MessageIds::isCanonical('doctrine', '9223372036854775807'));
        foreach (['007', '0', '-7', '7 ', '+7', '9223372036854775808', '1e3', '', '٣'] as $invalid) {
            self::assertFalse(MessageIds::isCanonical('doctrine', $invalid), $invalid);
        }
        self::assertTrue(MessageIds::isCanonical('redis', '1700000000000-0'));
        foreach (['1700000000000', '01-0', '1-01', '1-0-0', '*'] as $invalid) {
            self::assertFalse(MessageIds::isCanonical('redis', $invalid), $invalid);
        }
        self::assertFalse(MessageIds::isCanonical(null, '7'), 'no id format: no action');
        self::assertSame('7', MessageIds::stored(new Envelope(new \stdClass(), [new TransportMessageIdStamp(7)])));
        self::assertNull(MessageIds::stored(new Envelope(new \stdClass())));
    }

    public function testLockStoreClassification(): void
    {
        $dir = sys_get_temp_dir();
        self::assertSame(LockStoreInfo::LOCAL, LockStoreInfo::of(new FlockStore($dir))->kind);
        self::assertSame(LockStoreInfo::LOCAL, LockStoreInfo::of(new SemaphoreStore())->kind);
        self::assertSame(LockStoreInfo::UNSUITABLE, LockStoreInfo::of(new InMemoryStore())->kind, 'only one process');
        self::assertSame(LockStoreInfo::UNSUITABLE, LockStoreInfo::of(new NullStore())->kind);
        self::assertSame(LockStoreInfo::NONE, LockStoreInfo::of(null)->kind);
        self::assertTrue(LockStoreInfo::of(new \stdClass())->expiring(), 'unknown store: expiring (conservative)');
        $locks = new InsightLocks(new LockFactory(new InMemoryStore()), 'ns');
        $this->expectException(LockUnavailable::class);
        $locks->acquire('x', 0.1);
    }

    public function testLocksExcludeEachOtherWithinTheBudget(): void
    {
        $locks = new InsightLocks(new LockFactory(new FlockStore(sys_get_temp_dir())), 'mi_test_'.bin2hex(random_bytes(3)));
        $first = $locks->acquire('action.7', 0.1);
        self::assertNotNull($first);
        $start = hrtime(true);
        self::assertNull($locks->acquire('action.7', 0.2), 'second owner gets nothing within the budget');
        self::assertGreaterThanOrEqual(150_000_000, hrtime(true) - $start, 'the budget was used');
        self::assertNotNull($second = $locks->acquire('action.8', 0.1), 'other ids are independent');
        self::assertTrue($locks->confirm($first));
        $locks->release($first);
        $locks->release($second);
        self::assertNotNull($locks->acquire('action.7', 0.1));
    }

    public function testAuditDetailsAreBoundedWithAnExplicitMark(): void
    {
        $items = [];
        for ($i = 1; $i <= 400; ++$i) {
            $items[] = ['id' => (string) $i, 'status' => 'failed', 'reason' => str_repeat('r', 60)];
        }
        $bounded = AuditWriter::bounded(['operation' => 'retry', 'transport' => 'failed', 'counts' => ['failed' => 400], 'items' => $items]);
        self::assertLessThanOrEqual(AuditWriter::MAX_DETAILS_BYTES, \strlen((string) json_encode($bounded)));
        self::assertIsArray($bounded['items']);
        self::assertGreaterThan(0, $bounded['items_truncated'], 'cut marked explicitly');
        self::assertSame(['failed' => 400], $bounded['counts'], 'counters kept');
        $huge = AuditWriter::bounded(['operation' => 'retry', 'blob' => str_repeat('x', 40000)]);
        self::assertTrue($huge['truncated']);
        self::assertSame('retry', $huge['operation']);
        self::assertArrayNotHasKey('blob', $huge);
    }

    public function testContextAndStatusesAndStamps(): void
    {
        $context = new ActionContext('admin@example.test', ActionSource::Cli, 'cleanup');
        self::assertSame('cli', $context->source->value);
        foreach (['', '   ', str_repeat('a', 256), "admin\n"] as $invalid) {
            try {
                new ActionContext($invalid, ActionSource::Backend);
                self::fail('invalid actor accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame('failed', ActionStatus::NotFound->auditStatus());
        self::assertTrue(ActionStatus::Unknown->ambiguous());
        self::assertFalse(ActionStatus::Failed->ambiguous());
        self::assertSame(Capability::DISABLED, Capability::supported()->and(Capability::disabled('x'))->state);
        self::assertSame('first', Capability::unsupported('first')->and(Capability::disabled('second'))->reason, 'a further condition only restricts');
        $stamp = new ManualRetryStamp('0190a8d6-0000-7000-8000-000000000001', 3, 2);
        self::assertTrue($stamp->marks(3));
        self::assertFalse($stamp->marks(4), 'following automatic retries are not marked');
        $copy = unserialize(serialize($stamp));
        self::assertEquals($stamp, $copy);
        $broken = unserialize(str_replace('"attempt";i:3', '"attempt";i:-1', serialize($stamp)));
        self::assertInstanceOf(ManualRetryStamp::class, $broken);
        self::assertFalse($broken->marks(-1), 'invalid serialized values: no mark');
    }
}
