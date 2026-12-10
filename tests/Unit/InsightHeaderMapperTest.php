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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\ImportedMetadataStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MaskingRedactor;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MemoryLogger;
use Vivace\MessengerInsightBundle\Transport\InsightHeaderMapper;
use Vivace\MessengerInsightBundle\Transport\InsightHeaders;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;
use Vivace\MessengerInsightBundle\Transport\TransportRedaction;

/**
 * Interop header contract version 1:
 * export of the technical headers, optional label and tags headers with redaction and limits, defensive import with
 * case-insensitive names, conflicting duplicates, invalid values and reserved tags. Nothing throws, no value is logged.
 *
 * Proves [test-plan/TM-26, TM-27, TM-34]
 */
final class InsightHeaderMapperTest extends TestCase
{
    private const string TRACE = '01a2383b-9688-7001-9477-401f8629b26a';

    private TransportDiagnostics $diagnostics;

    protected function setUp(): void
    {
        $this->diagnostics = new TransportDiagnostics();
    }

    public function testTechnicalHeadersAreExportedFromTheLastValidValues(): void
    {
        $envelope = new Envelope(new PolicyMessage('x'), [
            new TraceStamp('not-a-uuid', 1), new TraceStamp(self::TRACE, 1_796_239_758_984),
            new AttemptStamp(2), new AttemptStamp(3), new EnqueueStamp(1_796_239_758_990), new EnqueueStamp(1_796_239_758_993),
        ]);
        self::assertSame([
            'x-insight-trace-id' => self::TRACE,
            'x-insight-dispatched-at' => '1796239758984',
            'x-insight-attempt' => '3',
            'x-insight-queued-at' => '1796239758993',
        ], $this->mapper()->toHeaders($envelope));
    }

    public function testAnAttemptOutsideTheInteropRangeIsNotExported(): void
    {
        $headers = $this->mapper()->toHeaders(new Envelope(new PolicyMessage('x'), [new TraceStamp(self::TRACE, null), new AttemptStamp(1_000_000_000)]));
        self::assertSame(['x-insight-trace-id' => self::TRACE], $headers, 'the native attempt limit stays separate; no invalid header');
    }

    public function testLabelsAndTagsAreNotExportedByDefault(): void
    {
        $headers = $this->mapper()->toHeaders(new Envelope(new PolicyMessage('x'), [new LabelStamp('order 42'), new TagsStamp('billing')]));
        self::assertArrayNotHasKey('x-insight-label', $headers);
        self::assertArrayNotHasKey('x-insight-tags', $headers);
    }

    public function testExportedLabelAndTagsAreRedactedValidatedAndWithoutBusinessReservedTags(): void
    {
        $mapper = $this->mapper(exportLabels: true, exportTags: true);
        $headers = $mapper->toHeaders(new Envelope(new PolicyMessage('x'), [new LabelStamp('order SECRET-iban42'), new TagsStamp('billing', 'retry:manual', 'schedule:nightly', 'Invalid Tag')]));
        self::assertSame('order ***', $headers['x-insight-label'] ?? null);
        self::assertSame('["billing"]', $headers['x-insight-tags'] ?? null, 'reserved technical tags never from a business source');
    }

    public function testExportedHeadersStayWithinTheHeaderLimits(): void
    {
        $label = InsightHeaderMapper::fitLabel(str_repeat('ä', 600));
        self::assertNotNull($label);
        self::assertSame(500, mb_strlen($label));
        self::assertLessThanOrEqual(2000, \strlen($label));
        $bytes = InsightHeaderMapper::fitLabel(str_repeat('😀', 500)); // 4 bytes each: the byte limit cuts first
        self::assertNotNull($bytes);
        self::assertSame(500, mb_strlen($bytes));
        self::assertLessThanOrEqual(2000, \strlen($bytes));
        self::assertTrue(mb_check_encoding($bytes, 'UTF-8'));
        $tags = InsightHeaderMapper::fitTags(array_map(static fn (int $i): string => str_repeat((string) $i, 64), range(0, 11)));
        self::assertNotNull($tags);
        $decoded = json_decode($tags, true);
        self::assertIsArray($decoded);
        self::assertLessThanOrEqual(10, \count($decoded));
        self::assertLessThanOrEqual(1024, \strlen($tags));
        self::assertNull(InsightHeaderMapper::fitTags(['Not Valid']));
    }

    public function testARedactorFailureExportsNoLabelAndNoTags(): void
    {
        $failing = new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                throw new \RuntimeException('redactor down');
            }
        };
        $mapper = $this->mapper(exportLabels: true, exportTags: true, redactor: $failing);
        $headers = $mapper->toHeaders(new Envelope(new PolicyMessage('x'), [new TraceStamp(self::TRACE, null), new LabelStamp('SECRET-raw'), new TagsStamp('billing')]));
        self::assertSame(['x-insight-trace-id' => self::TRACE], $headers, 'technical headers stay, never an unfiltered label or tag');
    }

    public function testNothingIsImportedWithoutAcceptance(): void
    {
        self::assertSame([], $this->mapper(accept: false)->toStamps(['x-insight-trace-id' => self::TRACE, 'x-insight-attempt' => '2']));
    }

    public function testAValidSetIsImportedWithCaseInsensitiveNames(): void
    {
        $stamps = $this->mapper()->toStamps([
            'X-Insight-Trace-Id' => self::TRACE,
            'X-INSIGHT-ATTEMPT' => '7',
            'x-insight-dispatched-at' => '1796239758984',
            'x-insight-queued-at' => 1_796_239_758_993, // broker header tables may hold integers
        ]);
        self::assertEquals([new TraceStamp(self::TRACE, 1_796_239_758_984), new AttemptStamp(7), new EnqueueStamp(1_796_239_758_993)], $stamps);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidHeaders(): iterable
    {
        yield 'uppercase uuid' => [['x-insight-trace-id' => strtoupper(self::TRACE)], 'invalid_uuid'];
        yield 'empty uuid' => [['x-insight-trace-id' => ''], 'empty'];
        yield 'uuid with braces' => [['x-insight-trace-id' => '{'.self::TRACE.'}'], 'invalid_uuid'];
        yield 'technical value over 64 bytes' => [['x-insight-trace-id' => str_repeat('a', 65)], 'too_long'];
        yield 'invalid utf-8' => [['x-insight-trace-id' => "\xC3\x28"], 'invalid_utf8'];
        yield 'array value' => [['x-insight-trace-id' => [self::TRACE]], 'not_a_string'];
        yield 'attempt zero' => [['x-insight-attempt' => '0'], 'invalid_attempt'];
        yield 'attempt leading zero' => [['x-insight-attempt' => '01'], 'invalid_attempt'];
        yield 'attempt above the import range' => [['x-insight-attempt' => '1000000000'], 'invalid_attempt'];
        yield 'attempt with sign' => [['x-insight-attempt' => '+1'], 'invalid_attempt'];
        yield 'attempt negative' => [['x-insight-attempt' => '-1'], 'invalid_attempt'];
        yield 'attempt decimal' => [['x-insight-attempt' => '1.0'], 'invalid_attempt'];
        yield 'attempt with whitespace' => [['x-insight-attempt' => ' 1'], 'invalid_attempt'];
        yield 'attempt integer zero' => [['x-insight-attempt' => 0], 'not_a_string'];
        yield 'time leading zero' => [['x-insight-trace-id' => self::TRACE, 'x-insight-dispatched-at' => '01796239758984'], 'invalid_time'];
        yield 'time not numeric' => [['x-insight-trace-id' => self::TRACE, 'x-insight-dispatched-at' => 'yesterday'], 'invalid_time'];
        yield 'time beyond the representable range' => [['x-insight-trace-id' => self::TRACE, 'x-insight-dispatched-at' => '999999999999999'], 'invalid_time'];
        yield 'dispatched without trace' => [['x-insight-dispatched-at' => '1796239758984'], 'without_trace'];
        yield 'queued before dispatched' => [['x-insight-trace-id' => self::TRACE, 'x-insight-dispatched-at' => '1796239758984', 'x-insight-queued-at' => '1796239758000'], 'contradictory_time'];
        yield 'conflicting duplicates' => [['x-insight-trace-id' => self::TRACE, 'X-Insight-Trace-Id' => '01a2383b-9688-7001-9477-401f8629b26b'], 'conflicting_duplicates'];
        yield 'unknown insight header' => [['x-insight-capture-payload' => '1'], 'unknown_header'];
    }

    /**
     * @param array<string, mixed> $headers
     */
    #[DataProvider('invalidHeaders')]
    public function testInvalidValuesAreIgnoredAndCountedWithoutTheirValue(array $headers, string $reason): void
    {
        $logger = new MemoryLogger(sys_get_temp_dir().'/mi-mapper-'.bin2hex(random_bytes(4)));
        $this->diagnostics = new TransportDiagnostics($logger);
        $stamps = $this->mapper()->toStamps($headers);
        self::assertArrayHasKey($reason, $this->diagnostics->ignoredHeaders, json_encode($this->diagnostics->ignoredHeaders) ?: '');
        if (\in_array($reason, ['invalid_attempt', 'not_a_string'], true)) {
            self::assertSame([], array_filter($stamps, static fn (StampInterface $s): bool => $s instanceof AttemptStamp), 'no attempt from an invalid value');
        }
        $logged = json_encode($logger->records) ?: '';
        foreach ($headers as $value) {
            if (\is_string($value) && \strlen($value) > 3 && mb_check_encoding($value, 'UTF-8')) {
                self::assertStringNotContainsString($value, $logged, 'no header value in the log');
            }
        }
    }

    public function testIdenticalDuplicatesInAnotherCaseAreNoConflict(): void
    {
        $stamps = $this->mapper()->toStamps(['x-insight-trace-id' => self::TRACE, 'X-INSIGHT-TRACE-ID' => self::TRACE]);
        self::assertEquals([new TraceStamp(self::TRACE, null)], $stamps);
    }

    public function testAQueuedTimeWithoutDispatchIsTakenOverAlone(): void
    {
        $stamps = $this->mapper()->toStamps(['x-insight-queued-at' => '1796239758993']);
        self::assertEquals([new EnqueueStamp(1_796_239_758_993)], $stamps);
    }

    public function testOnlyTheScheduleRunIdIsExportedAndOnlyWithTheOption(): void
    {
        $run = new ScheduleRunStamp(self::TRACE, 'nightly_reports', 'report.daily', 1_796_239_758_993, false);
        $envelope = new Envelope(new \stdClass(), [new TraceStamp(self::TRACE, null), $run, new TagsStamp('business')]);
        self::assertArrayNotHasKey('x-insight-schedule-run-id', $this->mapper()->toHeaders($envelope), 'not exported by default');
        $headers = $this->mapper(exportTags: true, exportScheduleRunId: true)->toHeaders($envelope);
        self::assertSame(self::TRACE, $headers['x-insight-schedule-run-id'] ?? null, 'the run id as external correlation');
        foreach ($headers as $value) {
            self::assertStringNotContainsString('nightly_reports', (string) $value, 'no schedule name');
            self::assertStringNotContainsString('report.daily', (string) $value, 'no task id');
        }
    }

    public function testTheScheduleRunIdIsNeverImported(): void
    {
        self::assertSame([], $this->mapper()->toStamps(['x-insight-schedule-run-id' => self::TRACE]), 'no local scheduler assignment from a foreign run id');
        self::assertSame([], $this->diagnostics->ignoredHeaders, 'a known header, not an error');
    }

    public function testLabelsAndTagsAreImportedOnlyWhenConfiguredRedactedAndWithoutReservedTags(): void
    {
        $headers = ['x-insight-label' => 'Invoice SECRET-iban', 'x-insight-tags' => '["billing","retry:manual","schedule:x","mail","billing","Bad Tag"]'];
        self::assertSame([], $this->mapper()->toStamps($headers), 'import of labels and tags is off by default');
        $stamps = $this->mapper(importLabels: true, importTags: true)->toStamps($headers);
        self::assertEquals([new ImportedMetadataStamp('Invoice ***', ['billing'])], $stamps);
        self::assertArrayHasKey('reserved_tag', $this->diagnostics->ignoredHeaders);
        self::assertArrayHasKey('invalid_tag', $this->diagnostics->ignoredHeaders);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTags(): iterable
    {
        yield 'not json' => ['[billing', 'invalid_json'];
        yield 'object' => ['{"a":"billing"}', 'invalid_structure'];
        yield 'nested' => ['[["billing"]]', 'invalid_json'];
        yield 'more than ten' => [json_encode(array_map(static fn (int $i): string => 't'.$i, range(1, 11))) ?: '', 'invalid_structure'];
        yield 'over 1024 bytes' => ['["'.str_repeat('a', 1030).'"]', 'too_long'];
    }

    #[DataProvider('invalidTags')]
    public function testInvalidTagHeadersAreIgnored(string $value, string $reason): void
    {
        self::assertSame([], $this->mapper(importTags: true)->toStamps(['x-insight-tags' => $value]));
        self::assertArrayHasKey($reason, $this->diagnostics->ignoredHeaders);
    }

    public function testAnOversizedOrEmptyLabelIsIgnored(): void
    {
        self::assertSame([], $this->mapper(importLabels: true)->toStamps(['x-insight-label' => str_repeat('a', 501)]));
        self::assertSame([], $this->mapper(importLabels: true)->toStamps(['x-insight-label' => '   ']));
        self::assertSame([], $this->mapper(importLabels: true)->toStamps(['x-insight-label' => str_repeat('a', 2001)]));
    }

    public function testInsightStampHeadersAreRecognizedRegardlessOfCaseAndLeadingBackslash(): void
    {
        foreach ([
            'X-Message-Stamp-Vivace\MessengerInsightBundle\Stamp\TraceStamp',
            'x-message-stamp-vivace\messengerinsightbundle\stamp\tracestamp',
            'X-Message-Stamp-\Vivace\MessengerInsightBundle\Stamp\TrackedStamp',
            'X-Message-Stamp-Vivace\MessengerInsightBundle\Stamp\NotExistingStamp',
        ] as $header) {
            self::assertTrue(InsightHeaders::isInsightStampHeader($header), $header);
        }
        foreach (['X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp', 'X-Message-Stamp-', 'type', 'x-insight-trace-id'] as $header) {
            self::assertFalse(InsightHeaders::isInsightStampHeader($header), $header);
        }
        self::assertSame([['type' => 'x'], 2], InsightHeaders::strip(['type' => 'x', 'X-Insight-Attempt' => '1', 'x-message-stamp-vivace\messengerinsightbundle\stamp\attemptstamp' => '[]'], true));
    }

    public function testTheNamePrefixOfTheStampHeadersIsTheNamespaceOfTheStampClasses(): void
    {
        // the stamp headers of a foreign producer may name bundle classes that do not exist or are not loaded: they are
        // recognized by the namespace of the bundle alone, which must therefore follow the real class names
        $namespace = substr(TraceStamp::class, 0, (int) strrpos(TraceStamp::class, '\\Stamp\\') + 1);
        $unknown = $namespace.'Stamp\\NotLoaded'.bin2hex(random_bytes(4)).'Stamp';
        self::assertFalse(class_exists($unknown, false));
        self::assertTrue(InsightHeaders::isInsightStampHeader(InsightHeaders::STAMP_HEADER_PREFIX.$unknown), $unknown);
        self::assertTrue(InsightHeaders::isInsightStampHeader(strtolower(InsightHeaders::STAMP_HEADER_PREFIX.'\\'.$unknown)), $unknown);
    }

    private function mapper(bool $accept = true, bool $exportLabels = false, bool $importLabels = false, bool $exportTags = false, bool $importTags = false, ?DataRedactorInterface $redactor = null, bool $exportScheduleRunId = false): InsightHeaderMapper
    {
        $redaction = new Redaction($redactor ?? new MaskingRedactor());

        return new InsightHeaderMapper(
            'interop_t',
            new TransportRedaction($redaction, new Limits(), $this->diagnostics),
            $this->diagnostics,
            new MetadataResolver($redaction, new Limits()),
            $accept,
            $exportLabels,
            $importLabels,
            $exportTags,
            $importTags,
            $exportScheduleRunId,
        );
    }
}
