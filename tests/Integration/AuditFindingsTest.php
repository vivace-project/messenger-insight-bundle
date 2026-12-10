<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\HandlerStartingEvent;
use Symfony\Component\Messenger\Event\HandlerSuccessEvent;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Stamp\ExecutionContextStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;
use Vivace\MessengerInsightBundle\Tracking\TrackingListener;

/**
 * Findings of an internal audit, each reproduced against the code before the correction:
 *  - native identifiers longer than the column were silently truncated (identity collisions);
 *  - handler details were collected without a running budget (temporary allocation per handler result);
 *  - very large map keys were JSON-encoded completely before the budget check;
 *  - a K2 report read from the cache was not checked against the report size and capture limits;
 *  - a captured map key with invalid UTF-8 made the DBAL JSON conversion fail: the whole execution was dropped;
 *  - labels and native identifiers with invalid UTF-8 were passed to the utf8mb4 columns unchanged;
 *  - an explicit capture "false" lost against a later "true" stamp (rank 3);
 *  - handler results of mails (SentMessage with the whole email) were captured despite the mail ban;
 *  - after a raw exception the attempt continued while an Insight-generated trace was lost;
 *  - timestamps after 9999-12-31 were accepted (DATETIME range of MySQL/MariaDB);
 *  - capture sizes were measured with unescaped JSON while DBAL stores escaped JSON;
 *  - the report size was measured as JSON while the cache stores PHP serialize();
 *  - anonymous exception classes carried the file path (and a NUL byte) into error_class;
 *  - an incomplete serialized capture stamp became an opt-in; an empty LabelStamp hid the other sources;
 *  - an invalid last TraceStamp discarded an earlier valid trace;
 *  - "enabled" with an env placeholder silently disabled the bundle instead of failing early.
 */
final class AuditFindingsTest extends InsightTestCase
{
    public function testA01IdentifiersLongerThanTheColumnAreNotTruncatedIntoFalseIdentities(): void
    {
        $this->bootApp();
        $prefix = str_repeat('tenant-0001-request-', 4); // 80 characters, identical first 64 characters
        $this->bus()->dispatch(new Envelope(new SyncMessage('id-1'), [new MessageIdStamp($prefix.'A'), new CorrelationStamp($prefix.'flow-1'), new CausationStamp($prefix.'cause-1')]));
        $this->bus()->dispatch(new Envelope(new SyncMessage('id-2'), [new MessageIdStamp($prefix.'B'), new CorrelationStamp($prefix.'flow-2'), new CausationStamp('short-cause')]));
        $rows = $this->executions();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertNull($row['message_id'], 'not representable in VARCHAR(64): no truncated (colliding) identity');
            self::assertNull($row['correlation_id']);
        }
        self::assertNull($rows[0]['causation_id']);
        self::assertSame('short-cause', $rows[1]['causation_id'], 'representable identifiers stay unchanged');
    }

    public function testA02HandlerDetailsAreBudgetedWhileCollecting(): void
    {
        $this->bootApp();
        $listener = $this->service('vivace_messenger_insight.tracking_listener');
        \assert($listener instanceof TrackingListener);
        $decision = new TrackingDecision(true, false, true, false);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::DirectSync, SyncMessage::class, null, null, null, 1, hrtime(true), $decision);
        $descriptors = [];
        $stamps = [new ExecutionContextStamp($context)];
        for ($i = 0; $i < 400; ++$i) {
            $descriptors[$i] = new HandlerDescriptor(static fn (): null => null, ['alias' => 'h'.$i]);
            $stamps[] = new HandledStamp(str_repeat('r', 15_000), $descriptors[$i]->getName());
        }
        $envelope = new Envelope(new SyncMessage('many'), $stamps);
        foreach ($descriptors as $descriptor) {
            $listener->onHandlerStarting(new HandlerStartingEvent($envelope, $descriptor));
            $listener->onHandlerSuccess(new HandlerSuccessEvent($envelope, $descriptor));
        }
        $collected = \strlen((string) Normalizer::encode($context->handlers));
        fwrite(\STDERR, \sprintf("\n[measurement] 400 handlers x 15 000 byte results: collected handler details %d bytes, %d entries, truncated %s\n", $collected, \count($context->handlers), var_export($context->handlerDetailsTruncated, true)));
        self::assertLessThanOrEqual(131_072 + 16_384, $collected, 'bounded by handler_details_bytes while collecting (one result of slack)');
        self::assertTrue($context->handlerDetailsTruncated);
    }

    public function testA03HugeMapKeysAreNotEncodedBeforeTheBudgetCheck(): void
    {
        $value = ['small' => 1, str_repeat('k', 30_000_000) => 2, 'after' => 3];
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        [$result, $truncated] = Normalizer::normalize($value, 3, 1024);
        $peak = memory_get_peak_usage() - $base;
        fwrite(\STDERR, \sprintf("\n[measurement] 30 MB map key: additional peak memory %.1f MB\n", $peak / 1048576));
        self::assertTrue($truncated);
        self::assertSame(['small' => 1, Normalizer::TRUNCATED => true], $result, 'key not shortened (no collisions), entry left out');
        self::assertLessThan(5 * 1048576, $peak, 'the oversized key was not JSON-encoded');
    }

    /**
     * @return iterable<string, array{\Closure(array<mixed>): array<mixed>}>
     */
    public static function manipulatedReports(): iterable
    {
        yield 'oversized payload (above the report limit)' => [static function (array $e): array {
            $e['payload'] = ['data' => str_repeat('p', 400_000)];

            return $e;
        }];
        yield 'label above the label limit' => [static function (array $e): array {
            $e['label'] = str_repeat('l', 5_000);

            return $e;
        }];
        yield 'too many tags' => [static function (array $e): array {
            $e['tags'] = array_map(static fn (int $i): string => 't'.$i, range(1, 50));

            return $e;
        }];
        yield 'invalid tag' => [static function (array $e): array {
            $e['tags'] = ['Bad Tag!'];

            return $e;
        }];
        yield 'negative run time' => [static function (array $e): array {
            $e['run_ms'] = -5;

            return $e;
        }];
        yield 'negative memory' => [static function (array $e): array {
            $e['memory_peak'] = -1;

            return $e;
        }];
        yield 'negative timestamp' => [static function (array $e): array {
            $e['finished_at_ms'] = -1000;

            return $e;
        }];
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $manipulate
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('manipulatedReports')]
    public function testA04ReportsAreCheckedAgainstTheLimitsWhenRead(\Closure $manipulate): void
    {
        $decision = new TrackingDecision(true, true, true, false);
        $delivery = new DeliveryContext('d-audit', 'async', Time::nowMs(), null, 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, SyncMessage::class, 'async', null, null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $context->finishedAt = Time::now();
        $context->runMs = 3;
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $report = ExecutionReport::fromDelivery($delivery, 262_144);
        \assert(null !== $report);
        $data = $report->toArray();
        \assert(\is_array($data['execution']));
        self::assertNotNull(ExecutionReport::fromArray($data, 'd-audit'), 'unchanged report accepted');
        $data['execution'] = $manipulate($data['execution']);
        self::assertNull(ExecutionReport::fromArray($data, 'd-audit'), 'a report outside the limits is rejected, never journalized');
    }

    public function testA06InvalidUtf8MapKeysDoNotDropTheExecution(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage('u8', 'x', ["\xC3\x28bad" => 'v', 'ok' => 'w']));
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertCount(1, $rows, 'execution journalized although a captured key was invalid UTF-8');
        $payload = $rows[0]['payload'];
        self::assertIsArray($payload);
        $data = $payload['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('w', $data['ok'] ?? null);
        foreach (array_keys($data) as $key) {
            self::assertTrue(mb_check_encoding((string) $key, 'UTF-8'));
        }
    }

    /**
     * Once the handler detail budget is exhausted, no further handler entry and no
     * further result capture happens (no entry after the truncation point, nothing measured).
     */
    public function testA02NoEntryIsCollectedAfterTheBudgetWasExhausted(): void
    {
        $this->bootApp();
        $listener = $this->service('vivace_messenger_insight.tracking_listener');
        \assert($listener instanceof TrackingListener);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::DirectSync, SyncMessage::class, null, null, null, 1, hrtime(true), new TrackingDecision(true, false, true, false));
        $descriptor = new HandlerDescriptor(static fn (): null => null, ['alias' => 'late']);
        $envelope = new Envelope(new SyncMessage('late'), [new ExecutionContextStamp($context), new HandledStamp('small result', $descriptor->getName())]);
        $context->handlerDetailsTruncated = true; // an earlier handler exhausted the budget
        $listener->onHandlerStarting(new HandlerStartingEvent($envelope, $descriptor));
        $listener->onHandlerSuccess(new HandlerSuccessEvent($envelope, $descriptor));
        self::assertSame([], $context->handlers, 'no entry after the truncation point');
        self::assertSame(0, $context->handlerDetailsBytes, 'nothing collected or measured after exhaustion');
    }

    /**
     * Names (here the bus name of a dispatch stamp) with invalid UTF-8 are scrubbed
     * before they reach the utf8mb4 columns; a server database would otherwise reject the whole execution.
     */
    public function testA07InvalidUtf8NamesAreScrubbed(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new Envelope(new SyncMessage('u8-bus'), [new BusNameStamp("bus-\xFF")]));
        $rows = $this->executions();
        self::assertCount(1, $rows);
        $bus = (string) self::s($rows[0], 'bus');
        self::assertTrue(mb_check_encoding($bus, 'UTF-8'), 'bus name scrubbed to valid UTF-8');
        self::assertStringStartsWith('bus-', $bus);
    }

    public function testA07InvalidUtf8LabelsAndIdentifiersNeverReachTheJournalUnchanged(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new Envelope(new SyncMessage('u8-label'), [new \Vivace\MessengerInsightBundle\Stamp\LabelStamp("Rechnung \xFF\xFE 7"), new MessageIdStamp("id-\xFF"), new CorrelationStamp('flow-ok')]));
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertTrue(mb_check_encoding((string) self::s($rows[0], 'label'), 'UTF-8'), 'label scrubbed to valid UTF-8');
        self::assertStringStartsWith('Rechnung ', (string) self::s($rows[0], 'label'));
        self::assertNull($rows[0]['message_id'], 'an identifier with invalid UTF-8 is not representable: null, never altered');
        self::assertSame('flow-ok', $rows[0]['correlation_id']);
    }

    public function testA09ExplicitCaptureFalseWinsOverALaterTrueStamp(): void
    {
        $policy = new \Vivace\MessengerInsightBundle\Tracking\TrackingPolicy(capturePayload: true, captureHandlerResults: true);
        $envelope = new Envelope(new SyncMessage('rank3'), [new \Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp(false), new \Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp(true), new \Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp(false), new \Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp(true)]);
        $decision = $policy->decide($envelope, DispatchKind::Worker);
        self::assertFalse($decision->capturePayload, 'explicit non-release wins regardless of the source');
        self::assertFalse($decision->captureHandlerResults);
    }

    public function testA10MailHandlerResultsAreNeverCaptured(): void
    {
        $policy = new \Vivace\MessengerInsightBundle\Tracking\TrackingPolicy(capturePayload: true, captureHandlerResults: true);
        $mail = new \Symfony\Component\Mailer\Messenger\SendEmailMessage((new \Symfony\Component\Mime\Email())->from('a@example.org')->to('b@example.org')->subject('s')->text('SECRET body'));
        $decision = $policy->decide(new Envelope($mail, [new \Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp()]), DispatchKind::Worker);
        self::assertTrue($decision->tracked);
        self::assertFalse($decision->captureHandlerResults, 'the SentMessage result carries the whole email: mail ban');
    }

    public function testA11RawFailureKeepsTheGeneratedTraceForTheNextAttempt(): void
    {
        $token = 'audit_a11_'.bin2hex(random_bytes(3));
        $this->bootApp(['token' => $token, 'insight' => ['enabled' => false]]);
        $this->bus()->dispatch(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage('no-trace', failTimes: 1, failure: 'after'));
        $this->bootApp(['token' => $token, 'keep_state' => true, 'no_schema' => true]);
        $this->consume(['async'], 2);
        $rows = $this->executions();
        self::assertSame([1, 2], self::attempts($rows));
        self::assertSame($rows[0]['trace_id'], $rows[1]['trace_id'], 'attempt 2 continues the trace generated for attempt 1');
    }

    public function testA12TimestampsBeyondTheDatetimeRangeAreUnknown(): void
    {
        $this->bootApp();
        // a transported TraceStamp from year 11476: kept as valid before the correction and journalized as dispatched_at
        $this->bus()->dispatch(new Envelope(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage('far-future'), [new \Vivace\MessengerInsightBundle\Stamp\TraceStamp('01938c4e-0000-7000-8000-0000000000aa', 300_000_000_000_000)]));
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['dispatched_at'], 'beyond DATETIME (MySQL/MariaDB would reject the whole record): unknown');
        self::assertNull(\Vivace\MessengerInsightBundle\Stamp\StampValues::unixMs(253_402_300_800_000), 'first millisecond of year 10000 is not representable');
    }

    public function testA13CaptureLimitHoldsForTheStoredJsonEncoding(): void
    {
        $capture = new \Vivace\MessengerInsightBundle\Capture\CaptureService(new \Vivace\MessengerInsightBundle\Privacy\Redaction(new \Vivace\MessengerInsightBundle\Privacy\NullDataRedactor()), new \Vivace\MessengerInsightBundle\Privacy\Limits(payloadBytes: 1000));
        $payload = $capture->payload((object) ['text' => str_repeat('€/ä', 500)], new \Vivace\MessengerInsightBundle\Privacy\CaptureContext(\Vivace\MessengerInsightBundle\Privacy\CaptureType::Payload, 'App\\M'));
        $stored = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION); // DBAL JsonType encoding
        self::assertLessThanOrEqual(1000, \strlen($stored), 'limit holds for the encoding the journal stores');
    }

    public function testA14ReportLimitHoldsForTheStoredCacheEncoding(): void
    {
        $decision = new TrackingDecision(true, true, false, false);
        $delivery = new DeliveryContext('d-a14', 'async', Time::nowMs(), null, 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, SyncMessage::class, 'async', null, null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        for ($i = 0; $i < 60; ++$i) {
            $context->handlers[] = ['name' => 'H'.$i, 'status' => 'success', 'run_ms' => 1.0, 'memory_delta' => 1, 'error_class' => null];
        }
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $report = ExecutionReport::fromDelivery($delivery, 6_000);
        $stored = null === $report ? 0 : \strlen(serialize($report->toArray())); // not publishable within the limit: nothing stored
        self::assertLessThanOrEqual(6_000, $stored, 'the default cache marshaller stores serialize(): measured on that encoding');
    }

    public function testA15AnonymousExceptionClassesCarryNoPath(): void
    {
        $capture = new \Vivace\MessengerInsightBundle\Capture\CaptureService(new \Vivace\MessengerInsightBundle\Privacy\Redaction(new \Vivace\MessengerInsightBundle\Privacy\NullDataRedactor()), new \Vivace\MessengerInsightBundle\Privacy\Limits());
        $error = $capture->error(new class('x') extends \RuntimeException {}, new \Vivace\MessengerInsightBundle\Privacy\CaptureContext(\Vivace\MessengerInsightBundle\Privacy\CaptureType::Exception, 'App\\M'));
        self::assertSame('RuntimeException@anonymous', $error['class'], 'no file path, no NUL byte in error_class');
    }

    public function testA16IncompleteCaptureStampsAreNoOptInAndEmptyLabelsAreAbsent(): void
    {
        $stamp = (new \ReflectionClass(\Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp::class))->newInstanceWithoutConstructor();
        $stamp->__unserialize(['v' => 2]);
        self::assertFalse($stamp->enabled, 'privacy by default: a stamp without a valid "enabled" is no opt-in');
        $results = (new \ReflectionClass(\Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp::class))->newInstanceWithoutConstructor();
        $results->__unserialize(['enabled' => 'yes']);
        self::assertFalse($results->enabled);
        $resolver = new \Vivace\MessengerInsightBundle\Metadata\MetadataResolver(new \Vivace\MessengerInsightBundle\Privacy\Redaction(new \Vivace\MessengerInsightBundle\Privacy\NullDataRedactor()), new \Vivace\MessengerInsightBundle\Privacy\Limits());
        $label = $resolver->resolve(new Envelope(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage('9'), [new \Vivace\MessengerInsightBundle\Stamp\LabelStamp('  ')]), null, null)['label'];
        self::assertSame('Order 9', $label, 'an empty LabelStamp is absent: the attribute label applies');
    }

    public function testA17AnInvalidLastTraceStampKeepsTheLastValidTrace(): void
    {
        $this->bootApp();
        $valid = '01938c4e-0000-7000-8000-0000000000bb';
        $this->bus()->dispatch(new Envelope(new SyncMessage('trace-valid-then-invalid'), [new \Vivace\MessengerInsightBundle\Stamp\TraceStamp($valid, null), new \Vivace\MessengerInsightBundle\Stamp\TraceStamp('', null)]));
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame($valid, $rows[0]['trace_id'], 'last valid value');
    }

    public function testA18EnvPlaceholderForTheKillSwitchFailsEarly(): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->bootApp(['insight' => ['enabled' => '%env(bool:MI_TEST_ENABLED)%'], 'no_schema' => true]);
    }
}
