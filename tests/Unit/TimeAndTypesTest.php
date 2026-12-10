<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\DBAL\Platforms\MySQL84Platform;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeSecondType;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\QueueTiming;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;
use Vivace\MessengerInsightBundle\Tracking\TransactionLevels;

/**
 * UTC millisecond and second types, queue timing and transaction dependencies.
 *
 * Proves [test-plan/TM-10, TM-17]
 */
final class TimeAndTypesTest extends TestCase
{
    public function testMillisecondTypeIsUtcIndependentOfTheDefaultTimeZone(): void
    {
        self::assertSame('Europe/Zurich', date_default_timezone_get());
        $type = new UtcDateTimeMsType();
        $platform = new MySQL84Platform();
        $local = new \DateTimeImmutable('2026-07-01 12:00:00.987', new \DateTimeZone('Europe/Zurich'));
        self::assertSame('2026-07-01 10:00:00.987', $type->convertToDatabaseValue($local, $platform));
        $back = $type->convertToPHPValue('2026-07-01 10:00:00.987', $platform);
        self::assertNotNull($back);
        self::assertSame('UTC', $back->getTimezone()->getName());
        self::assertSame('987', $back->format('v'));
        self::assertSame('00', $type->convertToPHPValue('2026-07-01 10:00:00', $platform)?->format('s'));
        self::assertSame('DATETIME', $type->getSQLDeclaration([], $platform), 'comparator sees the ordinary declaration');
    }

    public function testSecondTypeRoundsUp(): void
    {
        $type = new UtcDateTimeSecondType();
        $platform = new MySQL84Platform();
        self::assertSame('2026-07-01 10:00:01', $type->convertToDatabaseValue(new \DateTimeImmutable('2026-07-01 10:00:00.001', new \DateTimeZone('UTC')), $platform));
        self::assertSame('2026-07-01 10:00:00', $type->convertToDatabaseValue(new \DateTimeImmutable('2026-07-01 12:00:00', new \DateTimeZone('Europe/Zurich')), $platform));
    }

    public function testSecondTypeReadsUtc(): void
    {
        $type = new UtcDateTimeSecondType();
        $platform = new MySQL84Platform();
        self::assertSame('2026-07-01 10:00:00', $type->convertToPHPValue('2026-07-01 10:00:00', $platform)?->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $type->convertToPHPValue('2026-07-01 10:00:00.000', $platform)?->getTimezone()->getName());
        self::assertSame('2026-07-01 10:00:01', $type->convertToPHPValue(new \DateTimeImmutable('2026-07-01 10:00:00.5', new \DateTimeZone('UTC')), $platform)?->format('Y-m-d H:i:s'));
        self::assertNull($type->convertToPHPValue(null, $platform));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
        $this->expectException(\Doctrine\DBAL\Types\Exception\ValueNotConvertible::class);
        $type->convertToPHPValue('not a date', $platform);
    }

    public function testMillisecondTypeRejectsInvalidValues(): void
    {
        $type = new UtcDateTimeMsType();
        $platform = new MySQL84Platform();
        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertSame('UTC', $type->convertToPHPValue(new \DateTime('2026-07-01 12:00:00', new \DateTimeZone('Europe/Zurich')), $platform)?->getTimezone()->getName());
        $this->expectException(\Doctrine\DBAL\Types\Exception\ValueNotConvertible::class);
        $type->convertToPHPValue('31.12.2026', $platform);
    }

    public function testTimeConversionKeepsMilliseconds(): void
    {
        $ms = 1_764_500_000_123;
        self::assertSame($ms, Time::toMs(Time::fromMs($ms)));
        self::assertSame('123', Time::fromMs($ms)->format('v'));
    }

    public function testQueueTimingAndNegativeValues(): void
    {
        $context = $this->context();
        $envelope = new Envelope(new \stdClass(), [new EnqueueStamp(10_000), new DelayStamp(2000), new ReceivedStamp('async')]);
        QueueTiming::apply($context, $envelope, 15_000, 'async');
        self::assertSame(5000, $context->waitMs);
        self::assertSame(3000, $context->queueLatencyMs, 'planned delay is no backlog latency');

        $skew = $this->context();
        QueueTiming::apply($skew, new Envelope(new \stdClass(), [new EnqueueStamp(20_000), new ReceivedStamp('async')]), 15_000, 'async');
        self::assertNull($skew->waitMs, 'negative differences stay null, never 0');

        $failure = $this->context();
        QueueTiming::apply($failure, new Envelope(new \stdClass(), [new EnqueueStamp(10_000), new ReceivedStamp('async')]), 15_000, 'failed');
        self::assertNull($failure->queuedAt, 'received from another transport: no target queue timing');
        self::assertNotNull($failure->receivedAt);
    }

    public function testTransactionDependencies(): void
    {
        self::assertSame([], TransactionLevels::dependencies(['default' => 0], ['default' => 1]), 'own top-level transaction');
        self::assertSame(['default' => 1], TransactionLevels::dependencies(['default' => 1], ['default' => 2]), 'savepoint inside an enclosing transaction');
        self::assertSame(['default' => 1], TransactionLevels::dependencies(['default' => 1, 'other' => 0], ['default' => 1, 'other' => 0]), 'nothing opened: conservatively the open ones');
        self::assertSame([], TransactionLevels::dependencies(['default' => 1, 'other' => 0], ['default' => 1, 'other' => 1]), 'own transaction on another connection');
    }

    private function context(): ExecutionContext
    {
        return new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'X', 'async', null, null, 1, hrtime(true), new TrackingDecision(true, false, false, false));
    }
}
