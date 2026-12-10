<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Doctrine\DBAL\Connection as DbalConnection;

/**
 * Defensive reading of internal structures of the native transports (internal Symfony structures validated defensively,
 * an unknown structure yields "unknown" and the dependent capability stays off). Exact classes only, no
 * name heuristics, never a DSN or credential in a result.
 *
 * @internal
 */
final class NativeTransportIntrospection
{
    public const string DOCTRINE = 'Symfony\\Component\\Messenger\\Bridge\\Doctrine\\Transport\\DoctrineTransport';
    public const string REDIS = 'Symfony\\Component\\Messenger\\Bridge\\Redis\\Transport\\RedisTransport';
    public const string AMQP = 'Symfony\\Component\\Messenger\\Bridge\\Amqp\\Transport\\AmqpTransport';
    public const string IN_MEMORY = 'Symfony\\Component\\Messenger\\Transport\\InMemory\\InMemoryTransport';
    public const string SYNC = 'Symfony\\Component\\Messenger\\Transport\\Sync\\SyncTransport';
    public const string SCHEDULER = 'Symfony\\Component\\Scheduler\\Messenger\\SchedulerTransport';
    private const string DOCTRINE_CONNECTION = 'Symfony\\Component\\Messenger\\Bridge\\Doctrine\\Transport\\Connection';
    private const string REDIS_CONNECTION = 'Symfony\\Component\\Messenger\\Bridge\\Redis\\Transport\\Connection';
    private const string AMQP_CONNECTION = 'Symfony\\Component\\Messenger\\Bridge\\Amqp\\Transport\\Connection';

    /**
     * Physical queue of a native Doctrine transport: the DBAL connection object it writes with, its table and queue.
     *
     * @return array{connection: DbalConnection, table: string, queue: string}|null
     */
    public static function doctrine(object $transport): ?array
    {
        if (self::DOCTRINE !== $transport::class) {
            return null;
        }
        try {
            $connection = self::property($transport, 'connection');
            if (!\is_object($connection) || self::DOCTRINE_CONNECTION !== $connection::class) {
                return null;
            }
            $configuration = $connection->getConfiguration();
            $dbal = self::property($connection, 'driverConnection');
            if (!$dbal instanceof DbalConnection || !\is_string($configuration['table_name'] ?? null) || !\is_string($configuration['queue_name'] ?? null)) {
                return null;
            }

            return ['connection' => $dbal, 'table' => $configuration['table_name'], 'queue' => $configuration['queue_name']];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Native Redis options that decide whether an ack/reject really removes the stream entry (Redis listing includes
     * already delivered entries): null when not readable.
     *
     * @return array{delete_after_ack: bool, delete_after_reject: bool}|null
     */
    public static function redisDeletion(object $transport): ?array
    {
        if (self::REDIS !== $transport::class) {
            return null;
        }
        try {
            $connection = self::property($transport, 'connection');
            if (!\is_object($connection) || self::REDIS_CONNECTION !== $connection::class) {
                return null;
            }
            $ack = self::property($connection, 'deleteAfterAck');
            $reject = self::property($connection, 'deleteAfterReject');

            return \is_bool($ack) && \is_bool($reject) ? ['delete_after_ack' => $ack, 'delete_after_reject' => $reject] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether a Redis stream entry is delivered to a consumer of the transport's group and not acknowledged yet
     * (XPENDING): true in delivery, false not, null when not determinable.
     */
    public static function redisPending(object $transport, string $id): ?bool
    {
        if (self::REDIS !== $transport::class) {
            return null;
        }
        try {
            $connection = self::property($transport, 'connection');
            if (!\is_object($connection) || self::REDIS_CONNECTION !== $connection::class) {
                return null;
            }
            $stream = self::property($connection, 'stream');
            $group = self::property($connection, 'group');
            $redis = (new \ReflectionMethod($connection, 'getRedis'))->invoke($connection);
            if (!\is_string($stream) || !\is_string($group) || !\is_object($redis) || !method_exists($redis, 'xpending')) {
                return null;
            }
            $pending = $redis->xpending($stream, $group, $id, $id, 1);

            return \is_array($pending) ? [] !== $pending : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether the native AMQP transport waits for publisher confirms (option confirm_timeout): only then a returned
     * send is a broker-confirmed publication [tech-decisions/TD-060]. Null when not readable.
     */
    public static function amqpConfirms(object $transport): ?bool
    {
        if (self::AMQP !== $transport::class) {
            return null;
        }
        try {
            $connection = self::property($transport, 'connection');
            if (!\is_object($connection) || self::AMQP_CONNECTION !== $connection::class) {
                return null;
            }
            $options = self::property($connection, 'connectionOptions');

            if (!\is_array($options)) {
                return null;
            }
            $timeout = $options['confirm_timeout'] ?? '';

            return \is_scalar($timeout) ? '' !== (string) $timeout : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The target sender of a native OutboxSender (a retried envelope with RedeliveryStamp goes directly there).
     */
    public static function outboxTarget(object $sender): ?object
    {
        try {
            $target = self::property($sender, 'target');

            return \is_object($target) ? $target : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function shortClass(object $object): string
    {
        $class = $object::class;
        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }

    private static function property(object $object, string $name): mixed
    {
        $reflection = new \ReflectionObject($object);
        while (!$reflection->hasProperty($name)) {
            $reflection = $reflection->getParentClass();
            if (false === $reflection) {
                throw new \LogicException('Unknown internal structure.');
            }
        }

        return $reflection->getProperty($name)->getValue($object);
    }
}
