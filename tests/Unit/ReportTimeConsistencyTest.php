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
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Stamp\StampValues;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Time relations in a K2 report. Wall-clock points (UTC ms) and the
 * monotonic run time are different quantities: run_ms comes from hrtime in the executor and is never derived from or
 * checked against wall-clock points (hrtime is process-local, the wall clock may jump). The queue differences are
 * defined by the queue time rules as wait_ms = received_at - queued_at and queue_latency_ms = received_at - available_at, with
 * available_at = queued_at + delay >= queued_at; negative, contradictory or not determinable differences stay null.
 * The receiving process therefore takes a reported difference only when it equals that definition for the reported
 * points, otherwise it is unknown (null) - never a false negative or an artificial positive value. Plausible clock
 * differences between hosts (dispatching host vs. worker host) never reject a report; the points stay as observed.
 */
final class ReportTimeConsistencyTest extends TestCase
{
    private const int T = 1_764_590_400_000; // 2025-12-01 12:00:00 UTC

    public function testConsistentTimesAreTakenOverUnchanged(): void
    {
        $context = $this->take(['queued_at_ms' => self::T, 'available_at_ms' => self::T + 500, 'received_at_ms' => self::T + 2_000, 'wait_ms' => 2_000, 'queue_latency_ms' => 1_500, 'started_at_ms' => self::T + 2_010, 'finished_at_ms' => self::T + 2_050, 'run_ms' => 40]);
        self::assertSame([2_000, 1_500, 40], [$context->waitMs, $context->queueLatencyMs, $context->runMs]);
        self::assertSame(self::T + 500, null === $context->availableAt ? null : Time::toMs($context->availableAt));
    }

    /**
     * @return iterable<string, array{array<string, int|null>, array{?int, ?int, ?int}}>
     */
    public static function contradictions(): iterable
    {
        // expected: [wait_ms, queue_latency_ms, available_at_ms] after taking over the report
        yield 'wait differs from received - queued' => [['queued_at_ms' => self::T, 'received_at_ms' => self::T + 1_000, 'wait_ms' => 5], [null, null, null]];
        yield 'wait without queued_at' => [['received_at_ms' => self::T + 1_000, 'wait_ms' => 700], [null, null, null]];
        yield 'artificial positive wait despite received before queued' => [['queued_at_ms' => self::T, 'received_at_ms' => self::T - 300, 'wait_ms' => 50], [null, null, null]];
        yield 'latency differs from received - available' => [['queued_at_ms' => self::T, 'available_at_ms' => self::T + 100, 'received_at_ms' => self::T + 1_000, 'wait_ms' => 1_000, 'queue_latency_ms' => 10], [1_000, null, self::T + 100]];
        yield 'latency without available_at' => [['queued_at_ms' => self::T, 'received_at_ms' => self::T + 1_000, 'wait_ms' => 1_000, 'queue_latency_ms' => 900], [1_000, null, null]];
        yield 'available before queued' => [['queued_at_ms' => self::T, 'available_at_ms' => self::T - 1, 'received_at_ms' => self::T + 1_000, 'wait_ms' => 1_000, 'queue_latency_ms' => 1_001], [1_000, null, null]];
    }

    /**
     * @param array<string, int|null> $times
     * @param array{?int, ?int, ?int} $expected
     */
    #[DataProvider('contradictions')]
    public function testContradictoryDifferencesBecomeUnknown(array $times, array $expected): void
    {
        $context = $this->take($times);
        self::assertSame($expected, [$context->waitMs, $context->queueLatencyMs, null === $context->availableAt ? null : Time::toMs($context->availableAt)]);
    }

    public function testClockDifferenceBetweenHostsIsNoReasonToReject(): void
    {
        // dispatching host ahead of the worker host: received before queued; the executor reported the differences as unknown
        $context = $this->take(['queued_at_ms' => self::T, 'available_at_ms' => self::T, 'received_at_ms' => self::T - 800, 'wait_ms' => null, 'queue_latency_ms' => null]);
        self::assertSame([null, null], [$context->waitMs, $context->queueLatencyMs]);
        self::assertSame(self::T - 800, null === $context->receivedAt ? null : Time::toMs($context->receivedAt), 'observed points stay as observed');
    }

    public function testAMissingDifferenceIsNotInventedFromThePoints(): void
    {
        $context = $this->take(['queued_at_ms' => self::T, 'received_at_ms' => self::T + 1_000, 'wait_ms' => null]);
        self::assertNull($context->waitMs, 'no artificial value where the executor reported none');
    }

    public function testWallClockJumpKeepsTheObservedPointsAndTheMonotonicRunTime(): void
    {
        // wall clock set back by 5 s during the handler: finished before started, run time from hrtime unaffected
        $context = $this->take(['started_at_ms' => self::T + 5_000, 'finished_at_ms' => self::T + 1_000, 'run_ms' => 1_200]);
        self::assertSame([self::T + 5_000, self::T + 1_000, 1_200], [null === $context->startedAt ? null : Time::toMs($context->startedAt), null === $context->finishedAt ? null : Time::toMs($context->finishedAt), $context->runMs]);
    }

    public function testWallClockJumpForwardKeepsTheMonotonicRunTime(): void
    {
        $context = $this->take(['started_at_ms' => self::T, 'finished_at_ms' => self::T + 3_600_000, 'run_ms' => 15]);
        self::assertSame(15, $context->runMs, 'no run time derived from the wall clock');
    }

    public function testTimesAtTheDatabaseLimitAreAcceptedAndBeyondRejected(): void
    {
        $max = StampValues::MAX_MS; // 9999-12-31T23:59:59.999Z, DATETIME(3) upper limit
        $context = $this->take(['queued_at_ms' => $max - 1_000, 'received_at_ms' => $max, 'wait_ms' => 1_000, 'started_at_ms' => $max, 'finished_at_ms' => $max]);
        self::assertSame(1_000, $context->waitMs);
        self::assertNull(ExecutionReport::fromArray($this->report(['finished_at_ms' => $max + 1]), 'd-q11', 262_144, new Limits()), 'not representable point: damaged report');
        self::assertNull(ExecutionReport::fromArray($this->report(['wait_ms' => -1, 'queued_at_ms' => self::T, 'received_at_ms' => self::T]), 'd-q11', 262_144, new Limits()), 'negative duration: damaged report');
        self::assertNull(ExecutionReport::fromArray($this->report(['run_ms' => -5]), 'd-q11', 262_144, new Limits()), 'negative run time: damaged report');
    }

    public function testReportFinishTimeBeforeExecutionFinishTimeIsNotRejected(): void
    {
        $data = $this->report(['finished_at_ms' => self::T + 2_000]);
        $data['finished_at_ms'] = self::T + 1_000; // executor finish point (informational) set back by a clock jump
        self::assertNotNull(ExecutionReport::fromArray($data, 'd-q11', 262_144, new Limits()));
    }

    public function testUnknownTimesStayUnknown(): void
    {
        $context = $this->take([]);
        self::assertSame([null, null, null, null, null], [$context->queuedAt, $context->availableAt, $context->receivedAt, $context->waitMs, $context->queueLatencyMs]);
    }

    /**
     * @param array<string, int|null> $times
     */
    private function take(array $times): ExecutionContext
    {
        $decision = new TrackingDecision(true, false, false, false);
        $report = ExecutionReport::fromArray($this->report($times), 'd-q11', 262_144, new Limits(), $decision);
        self::assertNotNull($report, 'legitimate or merely contradictory times never reject the report');
        $delivery = new DeliveryContext('d-q11', 'async', Time::nowMs(), null, 2, $decision);
        $report->applyTo($delivery);
        \assert(null !== $delivery->execution);

        return $delivery->execution;
    }

    /**
     * @param array<string, int|null> $times
     *
     * @return array<mixed>
     */
    private function report(array $times): array
    {
        $decision = new TrackingDecision(true, false, false, false);
        $delivery = new DeliveryContext('d-q11', 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\Message', 'async', null, null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $context->handlers = [['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null]];
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $delivery->executorPid = 4242;
        $delivery->executorFinishedAtMs = self::T + 3_000;
        $report = ExecutionReport::fromDelivery($delivery, 262_144);
        \assert(null !== $report);
        $data = $report->toArray();
        \assert(\is_array($data['execution']));
        foreach (['queued_at_ms', 'available_at_ms', 'received_at_ms', 'started_at_ms', 'finished_at_ms', 'wait_ms', 'queue_latency_ms', 'run_ms'] as $key) {
            $data['execution'][$key] = $times[$key] ?? null;
        }

        return $data;
    }
}
