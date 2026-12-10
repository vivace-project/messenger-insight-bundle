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
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Resource bounds when the receiving process reads a K2 report. Data from the cache backend is
 * already deserialized (own trust boundary); the reading side must not multiply it: the cumulative byte volume of all
 * strings and keys is budgeted during the structural check, before storedSize()/serialize() and before any JSON
 * encoding of payloads or handler results. The raw byte sum is a lower bound of the serialized size, so the budget
 * never rejects a report that the final size check would accept (references excepted, which legitimate reports never
 * contain). The final size check stays unchanged.
 */
final class ReportResourceLimitTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): array<mixed>, int}>
     */
    public static function oversizedPayloads(): iterable
    {
        yield 'one very large string' => [static fn (): array => ['big' => str_repeat('a', 8_000_000)], 8_000_000];
        yield 'one very large map key' => [static fn (): array => [str_repeat('k', 8_000_000) => 1], 8_000_000];
        yield 'many large strings within the element budget' => [static fn (): array => array_map(static fn (int $i): string => str_repeat(\chr(97 + $i % 26), 200_000), range(1, 40)), 8_000_000];
        yield 'nested arrays with large strings' => [static function (): array {
            $value = ['leaf' => str_repeat('n', 1_000_000)];
            for ($i = 0; $i < 7; ++$i) {
                $value = ['blob' => str_repeat('b', 1_000_000), 'next' => $value];
            }

            return $value;
        }, 8_000_000];
    }

    /**
     * Final mutation run (B1b): the budget is checked at every string value, not only at the next key - an oversized
     * string as the very last element of the structure is rejected without being copied as well.
     */
    public function testOversizedTrailingStringIsRejectedWithoutCopyingIt(): void
    {
        foreach (['trailing field' => ['future_field' => str_repeat('f', 8_000_000)], 'trailing list element' => ['future_list' => ['small', str_repeat('g', 8_000_000)]]] as $case => $extra) {
            $data = self::validReport() + $extra; // appended after every known field
            gc_collect_cycles();
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $report = ExecutionReport::fromArray($data, 'd-q08', 262_144, new Limits());
            $extraMemory = memory_get_peak_usage() - $base;
            self::assertNull($report, $case);
            self::assertLessThan(1_048_576, $extraMemory, $case.': no copy');
        }
    }

    public function testOversizedUnknownAdditionalFieldsAreRejectedWithoutCopyingThem(): void
    {
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $data['future_field'] = str_repeat('f', 4_000_000);
        $handlers = $data['execution']['handlers'];
        \assert(\is_array($handlers) && \is_array($handlers[0] ?? null));
        $handlers[0]['debug'] = str_repeat('d', 4_000_000);
        $data['execution']['handlers'] = $handlers;
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $report = ExecutionReport::fromArray($data, 'd-q08', 262_144, new Limits());
        $extra = memory_get_peak_usage() - $base;
        self::assertNull($report);
        self::assertLessThan(1_048_576, $extra);
    }

    /**
     * UTF-8 characters that the journal JSON encoding escapes (\uXXXX): the raw bytes stay within the report budget,
     * the encoded payload exceeds the payload limit; rejected with a bounded encoding (at most a few times the raw size).
     */
    public function testUtf8WithHighEncodingExpansionIsJudgedOnTheEncodedSize(): void
    {
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $data['execution']['payload'] = ['text' => str_repeat("\u{2028}", 20_000)]; // 60 000 raw bytes, 120 000 encoded
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $report = ExecutionReport::fromArray($data, 'd-q08', 262_144, new Limits());
        $extra = memory_get_peak_usage() - $base;
        fwrite(\STDERR, \sprintf("\n[measurement] UTF-8 expansion: raw 60000 bytes, additional peak memory %.2f MB\n", $extra / 1048576));
        self::assertNull($report, 'payload limit applies to the encoded size');
        self::assertLessThan(2_097_152, $extra);
    }

    /**
     * @param \Closure(): array<mixed> $payload
     */
    #[DataProvider('oversizedPayloads')]
    public function testOversizedInputIsRejectedWithoutCopyingIt(\Closure $payload, int $inputBytes): void
    {
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $data['execution']['payload'] = $payload();
        $stored = \strlen(serialize($data)); // size as the cache would store it (measured before the reset)
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $t0 = hrtime(true);
        $report = ExecutionReport::fromArray($data, 'd-q08', 262_144, new Limits());
        $ms = (hrtime(true) - $t0) / 1e6;
        $extra = memory_get_peak_usage() - $base;
        fwrite(\STDERR, \sprintf("\n[measurement] %s: delivered by the cache %d bytes (stored size %d), additional peak memory of Insight %.2f MB, %.1f ms\n", $this->dataName(), $inputBytes, $stored, $extra / 1048576, $ms));
        self::assertNull($report);
        self::assertLessThan(1_048_576, $extra, 'no copy of the oversized input to determine its size');
    }

    public function testCyclesThroughReferencesEndAtTheDepthLimit(): void
    {
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $cycle = ['x' => 1];
        $cycle['self'] = &$cycle;
        $data['execution']['payload'] = $cycle;
        self::assertNull(ExecutionReport::fromArray($data, 'd-q08', 262_144, new Limits()));
    }

    /**
     * References let a small serialized report expand into a huge structure (serialize() writes back-references,
     * the JSON check of the payload expands them). Separate process with a memory limit of 128 MB: before the
     * correction the payload check exhausts the memory (fatal error, worker crash); afterwards the report is rejected.
     */
    public function testReferenceExpansionCannotExhaustTheMemory(): void
    {
        $process = new Process([\PHP_BINARY, '-d', 'memory_limit=128M', \dirname(__DIR__).'/Fixtures/reference-expansion.php']);
        $process->setTimeout(120);
        $process->run();
        fwrite(\STDERR, "\n[measurement] reference expansion: exit ".$process->getExitCode().' '.trim($process->getOutput()).' '.trim(substr($process->getErrorOutput(), 0, 300))."\n");
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('"rejected":true', $process->getOutput());
    }

    public function testTheFinalSizeCheckStaysExact(): void
    {
        $data = self::validReport();
        $size = \strlen(serialize($data));
        self::assertNotNull(ExecutionReport::fromArray($data, 'd-q08', $size, new Limits()), 'exactly the stored size: accepted');
        self::assertNull(ExecutionReport::fromArray($data, 'd-q08', $size - 1, new Limits()), 'one byte less: rejected');
    }

    /**
     * The largest report an executor produces with the default limits (payload and handler results at their capture
     * limits, 64 handlers within the total budget) is accepted unchanged.
     */
    public function testTheLargestLegitimateReportIsAccepted(): void
    {
        $limits = new Limits();
        $decision = new TrackingDecision(true, true, true, false);
        $delivery = new DeliveryContext('d-q08', 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\Message', 'async', Time::now(), null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $context->finishedAt = Time::now();
        $context->label = str_repeat('l', $limits->labelLength);
        $context->tags = array_map(static fn (int $i): string => 'tag'.$i, range(1, $limits->maxTags));
        $context->payload = ['p' => str_repeat('p', $limits->payloadBytes - 100)];
        $handlers = [['name' => 'App\\Big::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null, 'result' => str_repeat('r', $limits->handlerResultBytes - 100)]];
        for ($i = 1; $i < ExecutionReport::MAX_HANDLERS; ++$i) {
            $handlers[] = ['name' => 'App\\H'.$i.'::__invoke', 'status' => 'success', 'run_ms' => 0.1, 'memory_delta' => 0, 'error_class' => null];
        }
        $context->handlers = $handlers;
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $delivery->executorPid = 4242;
        $report = ExecutionReport::fromDelivery($delivery, 262_144);
        self::assertNotNull($report);
        self::assertFalse($report->truncated, 'precondition: nothing dropped by the executor');
        $taken = ExecutionReport::fromArray($report->toArray(), 'd-q08', 262_144, $limits, $decision);
        self::assertNotNull($taken);
        self::assertSame($report->execution, $taken->execution);
    }

    /**
     * At the smallest allowed report limit (16 KiB) the executor first drops the payload, then the handler
     * results (both marked); a report that still does not fit is not published at all - the receiving process then
     * handles the delivery like one without report (no artificial complete execution).
     */
    public function testTheSmallestReportLimitTruncatesOrDropsReliably(): void
    {
        $decision = new TrackingDecision(true, true, true, false);
        $make = static function (int $handlers, int $nameLength) use ($decision): DeliveryContext {
            $delivery = new DeliveryContext('d-q08', 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), 1, $decision);
            $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\Message', 'async', Time::now(), null, 1, hrtime(true), $decision);
            $context->handlerStarted = true;
            $context->payload = ['p' => str_repeat('p', 60_000)];
            $context->handlers = array_map(static fn (int $i): array => ['name' => 'App\\'.str_repeat('H', $nameLength).$i, 'status' => 'success', 'run_ms' => 1.0, 'memory_delta' => 0, 'error_class' => null, 'result' => str_repeat('r', 1_000)], range(1, $handlers));
            $delivery->execution = $context;
            $delivery->claimed = true;
            $delivery->handlerStarted = true;

            return $delivery;
        };
        $report = ExecutionReport::fromDelivery($make(8, 20), 16_384);
        self::assertNotNull($report);
        self::assertTrue($report->truncated);
        self::assertLessThanOrEqual(16_384, \strlen(serialize($report->toArray())));
        self::assertNotNull($report->execution);
        self::assertSame([\Vivace\MessengerInsightBundle\Privacy\Normalizer::TRUNCATED => 'report_size'], $report->execution['payload']);
        self::assertNotNull(ExecutionReport::fromArray($report->toArray(), 'd-q08', 16_384, new Limits()), 'truncated report accepted at 16 KiB');
        self::assertNull(ExecutionReport::fromDelivery($make(64, 250), 16_384), 'not representable even without captures: no report');
    }

    /**
     * @return array<mixed>
     */
    private static function validReport(): array
    {
        $decision = new TrackingDecision(true, true, true, false);
        $delivery = new DeliveryContext('d-q08', 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\Message', 'async', Time::now(), null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $context->finishedAt = Time::now();
        $context->handlers = [['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null]];
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $delivery->executorPid = 4242;
        $report = ExecutionReport::fromDelivery($delivery, 262_144);
        \assert(null !== $report);

        return $report->toArray();
    }
}
