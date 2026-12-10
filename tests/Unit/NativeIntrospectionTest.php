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
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection as AmqpConnection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection as RedisConnection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport;
use Vivace\MessengerInsightBundle\Transport\Capability;
use Vivace\MessengerInsightBundle\Transport\NativeTransportIntrospection;
use Vivace\MessengerInsightBundle\Transport\TransportRegistry;

/**
 * Defensive reading of native transport internals against the installed Symfony version: Redis
 * deletion options and the pending check, AMQP publisher confirms, and the capabilities that depend on them. Lazy
 * transports only - no broker is contacted; an unreachable broker makes the pending state unknown (conservative).
 */
final class NativeIntrospectionTest extends TestCase
{
    public function testRedisDeletionOptionsDecideTheCapabilities(): void
    {
        $default = self::redis('');
        $keep = self::redis('&delete_after_reject=0&delete_after_ack=0');
        self::assertSame(['delete_after_ack' => true, 'delete_after_reject' => true], NativeTransportIntrospection::redisDeletion($default));
        self::assertSame(['delete_after_ack' => false, 'delete_after_reject' => false], NativeTransportIntrospection::redisDeletion($keep));
        self::assertNull(NativeTransportIntrospection::redisPending($default, '1-0'), 'unreachable broker: unknown, never "not in delivery"');
        self::assertNull(NativeTransportIntrospection::redisDeletion(new \stdClass()));
        self::assertNull(NativeTransportIntrospection::redisPending(new \stdClass(), '1-0'));

        $registry = new TransportRegistry(new ServiceLocator(['rd_failed' => static fn (): RedisTransport => $default, 'rd_keep' => static fn (): RedisTransport => $keep, 'rd_regular' => static fn (): RedisTransport => self::redis('')]), ['rd_failed', 'rd_keep', 'rd_regular'], ['rd_failed', 'rd_keep'], [], true, allowRemove: false, removeOptIns: ['rd_regular' => true]);
        $failed = $registry->get('rd_failed');
        self::assertNotNull($failed);
        self::assertSame(['redis', 'redis_group_lag'], [$failed->idFormat, $failed->countSemantics]);
        self::assertTrue($failed->retry->isSupported());
        self::assertTrue($failed->remove->isSupported());
        $kept = $registry->get('rd_keep');
        $regular = $registry->get('rd_regular');
        self::assertNotNull($kept);
        self::assertNotNull($regular);
        self::assertSame('redis_delete_after_ack_disabled', $kept->retry->reason, 'the ack would leave the entry listed');
        self::assertSame('redis_delete_after_reject_disabled', $kept->remove->reason);
        self::assertTrue($regular->remove->isSupported(), 'regular Redis transport with explicit opt-in');
        self::assertSame(Capability::NOT_APPLICABLE, $regular->retry->state);
    }

    public function testAmqpCapabilitiesAndConfirms(): void
    {
        $amqp = new AmqpTransport(AmqpConnection::fromDsn('amqp://localhost:5699/%2f/mi_test'));
        self::assertFalse(NativeTransportIntrospection::amqpConfirms($amqp));
        self::assertNull(NativeTransportIntrospection::amqpConfirms(new \stdClass()));
        $registry = new TransportRegistry(new ServiceLocator(['amqp' => static fn (): AmqpTransport => $amqp]), ['amqp'], ['amqp'], [], true);
        $info = $registry->get('amqp');
        self::assertNotNull($info);
        self::assertSame(['amqp_ready', null], [$info->countSemantics, $info->idFormat]);
        self::assertSame('not_listable', $info->list->reason);
        self::assertSame('receiver_not_verified', $info->retry->reason, 'not listable: no positive membership');
        self::assertSame('amqp_no_remove_by_id', $info->remove->reason);
    }

    public function testUnavailableTransportsAreIsolated(): void
    {
        $registry = new TransportRegistry(new ServiceLocator(['broken' => static function (): never {
            throw new \RuntimeException('connection refused to secret-host');
        }]), ['broken'], [], [], false);
        $info = $registry->get('broken');
        self::assertNotNull($info);
        self::assertFalse($info->available);
        self::assertSame('transport_unavailable', $info->error, 'no exception message (it may contain a DSN)');
        self::assertSame(Capability::UNAVAILABLE, $info->count->state);
        self::assertSame('unknown', $info->failureMapping);
        self::assertNull($registry->get('nope'));
    }

    private static function redis(string $query): RedisTransport
    {
        return new RedisTransport(RedisConnection::fromDsn('redis://localhost:6399/mi_test_stream/mi_test_group/mi_test_consumer?lazy=1'.$query));
    }
}
