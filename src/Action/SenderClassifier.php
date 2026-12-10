<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

use Doctrine\DBAL\Connection as DbalConnection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Vivace\MessengerInsightBundle\Transport\NativeTransportIntrospection;

/**
 * Classification of an actually selected sender list.
 *
 * Allowed are only senders whose send() persists the message asynchronously and confirms it on return: the exact native
 * Doctrine and Redis transports, the native AMQP transport only with publisher confirms (confirm_timeout); a native
 * OutboxSender is classified by the sender it actually uses for this envelope. SyncTransport and In-Memory are refused;
 * every other sender (application decorators, other bridges, unknown classes) only with the explicit application
 * release retry_declared_async_transports (default empty) - the application is then responsible for that sender, also
 * for its transaction behavior. No routing engine: the list comes from the native senders locator or event.
 *
 * @internal
 */
final class SenderClassifier
{
    public const string PERSISTENT = 'persistent';
    public const string DECLARED = 'declared';
    public const string SYNC = 'sync';
    public const string NON_PERSISTENT = 'non_persistent';
    public const string UNCONFIRMED = 'unconfirmed';
    public const string UNCLASSIFIED = 'unclassified';

    /**
     * @param list<string> $declaredAsync transport names released by the application (retry_declared_async_transports)
     */
    public function __construct(
        private readonly array $declaredAsync = [],
    ) {
    }

    /**
     * @param iterable<mixed, object> $senders alias => sender, as selected natively
     *
     * @return array{allowed: bool, reason: string, senders: list<array{alias: string, class: string, kind: string}>, connections: list<DbalConnection>}
     */
    public function assess(iterable $senders, Envelope $envelope): array
    {
        $list = [];
        $connections = [];
        foreach ($senders as $alias => $sender) {
            $alias = \is_string($alias) ? $alias : NativeTransportIntrospection::shortClass($sender);
            $effective = $sender;
            if (OutboxSender::class === $sender::class) {
                // a retried envelope (RedeliveryStamp) bypasses the outbox and goes directly to the target (R4)
                $effective = null !== $envelope->last(RedeliveryStamp::class) ? NativeTransportIntrospection::outboxTarget($sender) : self::outboxStorage($sender);
            }
            $kind = null === $effective ? self::UNCLASSIFIED : $this->kind($alias, $effective);
            if (null !== $effective && null !== ($doctrine = NativeTransportIntrospection::doctrine($effective))) {
                $connections[] = $doctrine['connection'];
            }
            $list[] = ['alias' => $alias, 'class' => NativeTransportIntrospection::shortClass($effective ?? $sender), 'kind' => $kind];
        }
        $reason = match (true) {
            [] === $list => 'no_sender', // would be handled synchronously (allow_no_senders) or fail
            self::any($list, self::SYNC) => 'sync_sender',
            self::any($list, self::NON_PERSISTENT) => 'non_persistent_sender',
            self::any($list, self::UNCONFIRMED) => 'unconfirmed_sender',
            self::any($list, self::UNCLASSIFIED) => 'unclassified_sender',
            default => 'allowed',
        };

        return ['allowed' => 'allowed' === $reason, 'reason' => $reason, 'senders' => $list, 'connections' => $connections];
    }

    private function kind(string $alias, object $sender): string
    {
        return match ($sender::class) {
            NativeTransportIntrospection::SYNC => self::SYNC,
            NativeTransportIntrospection::IN_MEMORY => self::NON_PERSISTENT, // the copy would only live in this process
            NativeTransportIntrospection::DOCTRINE, NativeTransportIntrospection::REDIS => self::PERSISTENT,
            NativeTransportIntrospection::AMQP => true === NativeTransportIntrospection::amqpConfirms($sender) ? self::PERSISTENT : self::UNCONFIRMED,
            default => \in_array($alias, $this->declaredAsync, true) ? self::DECLARED : self::UNCLASSIFIED,
        };
    }

    private static function outboxStorage(object $sender): ?object
    {
        try {
            $outbox = (new \ReflectionProperty(OutboxSender::class, 'outbox'))->getValue($sender);

            return \is_object($outbox) ? $outbox : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param list<array{alias: string, class: string, kind: string}> $list
     */
    private static function any(array $list, string $kind): bool
    {
        return array_any($list, static fn (array $sender): bool => $kind === $sender['kind']);
    }
}
