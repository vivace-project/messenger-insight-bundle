<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\StampValues;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\HandlerEnvelopeProbe;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * The interop import range (1-999 999 999) is separated from
 * the native attempt counting; the technical limit is the journal column attempt INT (2 147 483 647). Above it the
 * attempt is not representable: journalized as null, no saturation, no invented number, stamps unchanged.
 */
final class AttemptLimitsTest extends InsightTestCase
{
    /**
     * @return iterable<string, array{int, ?int}>
     */
    public static function nextAttempts(): iterable
    {
        yield 'first attempt' => [0, 1];
        yield 'regular sequence' => [2, 3];
        yield 'just below the interop import limit' => [999_999_998, 999_999_999];
        yield 'interop import limit' => [999_999_999, 1_000_000_000];
        yield 'native counting above the interop limit' => [1_500_000_000, 1_500_000_001];
        yield 'last representable attempt' => [2_147_483_646, 2_147_483_647];
        yield 'technical maximum reached: not representable' => [2_147_483_647, null];
        yield 'beyond the technical maximum' => [\PHP_INT_MAX, null];
        yield 'negative (no valid stamp semantics)' => [-1, null];
    }

    #[DataProvider('nextAttempts')]
    public function testNextAttemptWithoutSaturationOrOverflow(int $previous, ?int $expected): void
    {
        self::assertSame($expected, StampValues::nextAttempt($previous));
    }

    /**
     * @return iterable<string, array{list<int>, ?int, list<list<int>>}>
     */
    public static function workerDeliveries(): iterable
    {
        yield 'interop import limit is no native limit' => [[999_999_999], 1_000_000_000, [[1_000_000_000]]];
        yield 'last representable attempt' => [[2_147_483_646], 2_147_483_647, [[2_147_483_647]]];
        yield 'not representable: null, stamps unchanged' => [[2_147_483_647], null, [[2_147_483_647]]];
        yield 'invalid larger stamp is ignored' => [[5, 2_147_483_647 + 1], 6, [[6]]];
    }

    /**
     * Real serialization over the doctrine transport and a worker delivery.
     *
     * @param list<int>       $stamps
     * @param list<list<int>> $handlerStamps
     */
    #[DataProvider('workerDeliveries')]
    public function testWorkerDeliveryJournalizesTheNativeAttempt(array $stamps, ?int $expected, array $handlerStamps): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new Envelope(new AsyncMessage('attempt-limit'), array_map(static fn (int $a): AttemptStamp => new AttemptStamp($a), $stamps)));
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame($expected, self::i($rows[0], 'attempt'));
        self::assertSame('handled', self::s($rows[0], 'outcome'));
        $probe = $this->service(HandlerEnvelopeProbe::class);
        \assert($probe instanceof HandlerEnvelopeProbe);
        $valid = array_map(static fn (array $list): array => array_values(array_filter($list, static fn (int $a): bool => (new AttemptStamp($a))->isValid())), $probe->attemptStamps);
        self::assertSame($handlerStamps, $valid);
    }

    /**
     * @return iterable<string, array{mixed, ?int}> -1: report rejected
     */
    public static function reportAttempts(): iterable
    {
        yield 'technical maximum' => [2_147_483_647, 2_147_483_647];
        yield 'above the interop limit' => [1_000_000_000, 1_000_000_000];
        yield 'not representable stays null' => [null, null];
        // a damaged required value rejects the whole report (handled like a missing report)
        yield 'manipulated: too large' => [2_147_483_648, -1];
        yield 'manipulated: zero' => [0, -1];
        yield 'manipulated: string' => ['7', -1];
    }

    #[DataProvider('reportAttempts')]
    public function testK2ReportKeepsLargeAttemptsAndRejectsInvalidOnes(mixed $attempt, ?int $expected): void
    {
        $decision = new TrackingDecision(true, false, false, false);
        $delivery = new DeliveryContext('d-attempt', 'async', Time::nowMs(), null, 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), \is_int($attempt) && $attempt <= StampValues::MAX_ATTEMPT ? $attempt : null, DispatchKind::Worker, AsyncMessage::class, 'async', null, null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $report = ExecutionReport::fromDelivery($delivery, 262144);
        \assert(null !== $report);
        $data = $report->toArray();
        \assert(\is_array($data['execution']));
        $data['execution']['attempt'] = $attempt; // as written by an executor (or manipulated in the cache)
        $taken = ExecutionReport::fromArray($data, 'd-attempt');
        if (-1 === $expected) {
            self::assertNull($taken, 'manipulated attempt: report rejected');

            return;
        }
        self::assertNotNull($taken);
        $receiving = new DeliveryContext('d-attempt', 'async', Time::nowMs(), null, 2, $decision);
        $taken->applyTo($receiving);
        self::assertSame($expected, $receiving->execution?->attempt);
    }
}
