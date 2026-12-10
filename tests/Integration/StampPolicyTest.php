<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\StampProbe;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;

/**
 * Transport stamp policy on real Doctrine transports. The stored transport rows (body and headers) are inspected after
 * every step of a lifecycle, not prepared envelopes.
 *
 * Proves [test-plan/TM-27, TM-28, TM-30]
 */
final class StampPolicyTest extends InsightTestCase
{
    public function testNoneKeepsInsightStampsAndHeadersOutOfEveryStoredRowOfALifecycle(): void
    {
        $this->policyApp(['pol_none' => ['stamp_mode' => 'none'], 'pol_failed' => ['stamp_mode' => 'none']], [
            'pol_none' => ['dsn' => self::dsn('pol_none'), 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0], 'failure_transport' => 'pol_failed'],
            'pol_failed' => ['dsn' => self::dsn('pol_failed')],
        ], ['pol_none']);
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('n1', failTimes: 2), [new LabelStamp('Order SECRET-x'), new TagsStamp('billing'), new TrackedStamp(), new CapturePayloadStamp(true), new TraceStamp($trace, 1_796_000_000_000)]));
        $seen = $this->assertRowsWithoutInsight('first send');
        $this->consume(['pol_none']); // attempt fails, automatic retry
        $seen = array_merge($seen, $this->assertRowsWithoutInsight('automatic retry'));
        self::assertStringContainsString('RedeliveryStamp', implode("\n", $seen), 'native stamps stay');
        $this->consume(['pol_none']); // fails again: native failure forwarding
        $this->assertRowsWithoutInsight('failure forwarding');
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_failed'"));
        $this->failedRetry('pol_failed'); // native manual failure retry (CLI): succeeds
        $this->assertRowsWithoutInsight('manual retry', false);

        $rows = $this->executions();
        self::assertSame(['retrying', 'failed', 'handled'], self::col($rows, 'outcome'));
        self::assertSame(['1', '1', '1'], self::col($rows, 'attempt'), 'attempt break at every none boundary (documented)');
        $traces = self::col($rows, 'trace_id');
        self::assertCount(3, array_unique($traces), 'every delivery over a none boundary starts its own trace');
        self::assertNotContains($trace, $traces);
        self::assertSame([null, null, null], self::col($rows, 'label'), 'labels do not cross a none boundary');
        $probe = $this->service(StampProbe::class);
        \assert($probe instanceof StampProbe);
        foreach ($probe->seen as $seenByHandler) {
            self::assertSame([], array_intersect($seenByHandler['classes'], [LabelStamp::class, TagsStamp::class, TrackedStamp::class, CapturePayloadStamp::class]), 'no transported Insight stamp reaches the handler');
        }
    }

    public function testANativeFailureTransportOfANoneTransportFollowsItsOwnPolicy(): void
    {
        $this->policyApp(['pol_none' => ['stamp_mode' => 'none']], [
            'pol_none' => ['dsn' => self::dsn('pol_none'), 'retry_strategy' => ['max_retries' => 0]],
        ], ['pol_none']);
        $this->bus()->dispatch(new PolicyMessage('n2', failTimes: 1));
        $this->consume(['pol_none']);
        $failed = $this->rows('failed');
        self::assertCount(1, $failed);
        self::assertStringContainsString(InsightNames::stampNamespace(), $failed[0], 'the policy of the actual target transport decides');
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function fanOutOrders(): iterable
    {
        yield 'native first' => [['pol_native', 'pol_none']];
        yield 'none first' => [['pol_none', 'pol_native']];
    }

    /**
     * @param list<string> $routing
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fanOutOrders')]
    public function testEachSenderOfAFanOutAppliesOnlyItsOwnPolicy(array $routing): void
    {
        $this->policyApp(['pol_none' => ['stamp_mode' => 'none']], [
            'pol_native' => ['dsn' => self::dsn('pol_native')],
            'pol_none' => ['dsn' => self::dsn('pol_none')],
        ], $routing);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('f1'), [new LabelStamp('fan-out label')]));
        $native = $this->rows('pol_native');
        $none = $this->rows('pol_none');
        self::assertCount(1, $native);
        self::assertCount(1, $none);
        self::assertStringContainsString(InsightNames::stampNamespace().'\TraceStamp', $native[0]);
        self::assertStringContainsString('fan-out label', $native[0]);
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $none[0]);
        $this->consume(['pol_native', 'pol_none'], 2);
        $rows = $this->executions();
        self::assertCount(2, $rows);
        self::assertSame(['fan-out label', null], [self::s($rows[0], 'label') ?? self::s($rows[1], 'label'), null], 'the native branch keeps its label');
    }

    public function testInteropExportsOnlyHeadersAndAnAcceptingTransportContinuesTraceAndAttempt(): void
    {
        $this->policyApp(['pol_interop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true]]], [
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
        ], ['pol_interop']);
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('i1', failTimes: 1), [new TraceStamp($trace, 1_796_000_000_000), new LabelStamp('not exported')]));
        $first = $this->rows('pol_interop')[0];
        $headers = $this->headers('pol_interop')[0];
        self::assertSame($trace, $headers['x-insight-trace-id'] ?? null);
        self::assertSame('1796000000000', $headers['x-insight-dispatched-at'] ?? null);
        self::assertArrayHasKey('x-insight-queued-at', $headers, 'encode-time queue time of this transport');
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $first);
        self::assertStringNotContainsString('not exported', $first, 'labels only with export_labels');
        $this->consume(['pol_interop']); // fails: retry through the native interop retry path
        $retryHeaders = $this->headers('pol_interop')[0];
        self::assertSame('1', $retryHeaders['x-insight-attempt'] ?? null);
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $this->rows('pol_interop')[0], 'no Insight stamp header on the native retry path');
        $this->consume(['pol_interop']);
        $rows = $this->executions();
        self::assertSame([$trace, $trace], self::col($rows, 'trace_id'));
        self::assertSame(['1', '2'], self::col($rows, 'attempt'));
    }

    public function testRetriesOnANonAcceptingInteropTransportDoNotContinueTraceAndAttempt(): void
    {
        $this->policyApp(['pol_interop' => ['stamp_mode' => 'interop']], [
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
        ], ['pol_interop']);
        $this->bus()->dispatch(new PolicyMessage('i2', failTimes: 1));
        $this->consume(['pol_interop']);
        self::assertStringContainsString('RedeliveryStamp', $this->rows('pol_interop')[0], 'native retry stamps stay');
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $this->rows('pol_interop')[0]);
        $this->consume(['pol_interop']);
        $rows = $this->executions();
        self::assertSame(['1', '1'], self::col($rows, 'attempt'), 'without acceptance the attempt does not continue (documented)');
        self::assertNotSame(self::s($rows[0], 'trace_id'), self::s($rows[1], 'trace_id'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function manipulatedTransports(): iterable
    {
        yield 'interop, not accepting' => ['pol_interop', false];
        yield 'interop, accepting' => ['pol_interop', true];
        yield 'none' => ['pol_none', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('manipulatedTransports')]
    public function testManipulatedInsightHeadersNeverBreakOrSteerTheProcessing(string $transport, bool $accept): void
    {
        $this->policyApp([
            'pol_interop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => $accept]],
            'pol_none' => ['stamp_mode' => 'none'],
        ], [
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer'],
            'pol_none' => ['dsn' => self::dsn('pol_none'), 'serializer' => 'messenger.transport.symfony_serializer'],
        ], ['pol_interop']);
        $foreignTrace = Uuid::v7()->toRfc4122();
        $headers = [
            'type' => PolicyMessage::class,
            'Content-Type' => 'application/json',
            // a native retry header proves no trusted origin; without the defensive filter the native
            // decoding would interpret the following Insight stamp headers (and fail on the broken one)
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":1,"redeliveredAt":"2026-12-02T10:00:00+00:00"}]',
            'X-Message-Stamp-Vivace\MessengerInsightBundle\Stamp\UntrackedStamp' => '[{}]',
            'x-message-stamp-vivace\messengerinsightbundle\stamp\capturepayloadstamp' => '[{"capture":true}]',
            'X-Message-Stamp-\Vivace\MessengerInsightBundle\Stamp\TraceStamp' => '{broken json',
            'x-insight-trace-id' => $foreignTrace,
            'x-insight-attempt' => '999999999999',
            'x-insight-capture-payload' => '1',
            'x-insight-queued-at' => 'yesterday',
        ];
        $this->insertRow($transport, '{"id":"m1","failTimes":0,"dispatchChild":false,"sleepMs":0,"writeBusinessRow":false}', $headers);
        $this->consume([$transport]);
        $rows = $this->executions();
        self::assertCount(1, $rows, 'the manipulated message was processed and tracked (no injected UntrackedStamp)');
        self::assertSame('handled', self::s($rows[0], 'outcome'), 'invalid foreign Insight headers do not break the processing');
        self::assertNull($rows[0]['payload'], 'no capture through an injected stamp or header');
        self::assertSame('1', self::s($rows[0], 'attempt'), 'invalid attempt ignored');
        if ('pol_interop' === $transport && $accept) {
            self::assertSame($foreignTrace, self::s($rows[0], 'trace_id'), 'an accepting interop transport takes over a valid external trace (unauthenticated observation data)');
        } else {
            self::assertNotSame($foreignTrace, self::s($rows[0], 'trace_id'), 'no foreign trace without acceptance');
        }
        $diagnostics = $this->service('vivace_messenger_insight.transport.diagnostics');
        \assert($diagnostics instanceof TransportDiagnostics);
        self::assertGreaterThan(0, $diagnostics->headersRemoved, 'Insight stamp headers removed before the native decoding');
    }

    /**
     * A row stored while the transport was still native (rolling policy change) carries Insight stamps in its PHP
     * body: a none transport drops them after the decoding, they never steer tracking or capture.
     */
    public function testANoneTransportDropsInsightStampsOfAStoredPhpBody(): void
    {
        $this->policyApp(['pol_none' => ['stamp_mode' => 'none']], ['pol_none' => ['dsn' => self::dsn('pol_none')]], ['pol_none']);
        $trace = Uuid::v7()->toRfc4122();
        $envelope = new Envelope(new PolicyMessage('p-old'), [new \Vivace\MessengerInsightBundle\Stamp\UntrackedStamp(), new CapturePayloadStamp(true), new TraceStamp($trace, null), new LabelStamp('old label')]);
        $encoded = (new \Symfony\Component\Messenger\Transport\Serialization\PhpSerializer())->encode($envelope);
        $this->insertRow('pol_none', $encoded['body'], $encoded['headers'] ?? []);
        $this->consume(['pol_none']);
        $rows = $this->executions();
        self::assertCount(1, $rows, 'the stored UntrackedStamp does not cross the none boundary');
        self::assertNull($rows[0]['payload']);
        self::assertNotSame($trace, self::s($rows[0], 'trace_id'));
        self::assertNull(self::s($rows[0], 'label'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignSerializers(): iterable
    {
        yield 'delegating' => ['mi_test.serializer.delegating'];
        yield 'selective (keeps Insight stamps natively)' => ['mi_test.serializer.selective'];
        yield 'discarding' => ['mi_test.serializer.discarding'];
        yield 'opaque' => ['mi_test.serializer.opaque'];
    }

    /**
     * None works around unknown application serializers without replacing them; nothing Insight-owned
     * reaches their output, and Insight stamps they would decode are removed.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignSerializers')]
    public function testNoneWorksAroundUnknownApplicationSerializers(string $serializer): void
    {
        $this->policyApp(['pol_none' => ['stamp_mode' => 'none']], ['pol_none' => ['dsn' => self::dsn('pol_none'), 'serializer' => $serializer]], ['pol_none']);
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('fs1'), [new LabelStamp('foreign SECRET-x'), new TraceStamp($trace, null), new CapturePayloadStamp(true)]));
        $row = $this->businessConnection()->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'pol_none'");
        self::assertIsArray($row);
        $body = (string) self::s($row, 'body');
        $decoded = base64_decode($body, true);
        $text = stripslashes($body)."\n".stripslashes(false === $decoded ? '' : $decoded)."\n".(string) self::s($row, 'headers');
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $text);
        self::assertStringNotContainsString('SECRET', $text);
        $this->consume(['pol_none']);
        $rows = $this->executions();
        self::assertSame(['handled'], self::col($rows, 'outcome'));
        self::assertNotSame($trace, self::s($rows[0], 'trace_id'));
        self::assertNull($rows[0]['payload']);
        $effective = $this->service('vivace_messenger_insight.integration_diagnostics');
        \assert($effective instanceof \Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics);
        $transports = $effective->report()['transports'];
        self::assertIsArray($transports);
        self::assertIsArray($transports['pol_none']);
        self::assertFalse($transports['pol_none']['serializer_known'], 'reported as unknown: no policy guarantee beyond none');
    }

    public function testInteropRequiresANativeInteropSerializer(): void
    {
        $this->expectExceptionMessageMatches('/"pol_php" uses stamp_mode "interop", but its serializer .* is not a native InteropSerializer/');
        $this->policyApp(['pol_php' => ['stamp_mode' => 'interop']], ['pol_php' => ['dsn' => self::dsn('pol_php')]], ['pol_php']);
    }

    public function testOverridesOfUnknownTransportsAreRejected(): void
    {
        $this->expectExceptionMessageMatches('/"pol_missing" is not a configured Messenger transport/');
        $this->policyApp(['pol_missing' => ['stamp_mode' => 'none']], [], ['async']);
    }

    public function testImportingLabelsWithoutHeaderAcceptanceIsRejected(): void
    {
        $this->expectExceptionMessageMatches('/import_labels and import_tags require accept_headers/');
        $this->policyApp(['pol_interop' => ['stamp_mode' => 'interop', 'interop' => ['import_labels' => true]]], [
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer'],
        ], ['pol_interop']);
    }

    public function testThereIsNoFourthMode(): void
    {
        $this->expectExceptionMessageMatches('/interop_trusted/');
        $this->policyApp(['pol_interop' => ['stamp_mode' => 'interop_trusted']], [
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer'],
        ], ['pol_interop']);
    }

    public function testTheKillSwitchKeepsTheTransportBoundaries(): void
    {
        $this->policyApp([
            'pol_none' => ['stamp_mode' => 'none'],
            'pol_interop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true, 'export_labels' => true]],
        ], [
            'pol_native' => ['dsn' => self::dsn('pol_native')],
            'pol_none' => ['dsn' => self::dsn('pol_none')],
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer'],
        ], ['pol_native', 'pol_none', 'pol_interop'], ['enabled' => false]);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('k1'), [new LabelStamp('explicit app label'), new TraceStamp(Uuid::v7()->toRfc4122(), null)]));
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $this->rows('pol_none')[0], 'none stays strict');
        self::assertStringNotContainsStringIgnoringCase('x-insight', $this->rows('pol_interop')[0], 'no active Insight headers with the kill-switch');
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $this->rows('pol_interop')[0]);
        self::assertStringContainsString('explicit app label', $this->rows('pol_native')[0], 'explicit application stamps follow the native policy (documented)');
        $this->insertRow('pol_interop', '{"id":"k2","failTimes":0,"dispatchChild":false,"sleepMs":0,"writeBusinessRow":false}', [
            'type' => PolicyMessage::class,
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":1,"redeliveredAt":"2026-12-02T10:00:00+00:00"}]',
            'X-Message-Stamp-Vivace\MessengerInsightBundle\Stamp\TraceStamp' => '{broken json',
        ]);
        // without Insight tracking the interop boundary still decodes defensively: the broken Insight stamp header is
        // removed before the native decoding
        $this->consume(['pol_interop'], 2);
        self::assertSame(2, $this->policyRuns(['k1', 'k2']), 'both interop messages handled');
    }

    public function testASignedNoneTransportIsVerifiedBeforeThePolicyFilters(): void
    {
        $this->policyApp(['pol_none' => ['stamp_mode' => 'none']], [
            'pol_none' => ['dsn' => self::dsn('pol_none'), 'sign' => true, 'retry_strategy' => ['max_retries' => 0]],
            'failed' => ['dsn' => self::dsn('failed'), 'sign' => true], // a signing transport needs a signing failure transport
        ], ['pol_none']);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('s1'), [new LabelStamp('signed')]));
        $headers = $this->headers('pol_none')[0];
        self::assertArrayHasKey('Body-Sign', $headers, 'native signing active');
        self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $this->rows('pol_none')[0], 'Insight stamps removed before signing');
        $this->consume(['pol_none']);
        self::assertSame(['handled'], self::col($this->executions(), 'outcome'), 'the unchanged signed data verifies');
        // an Insight header added to a signed message is part of the verified data: the native signature check rejects
        // it before the policy could remove it (the policy never repairs signed data)
        $this->bus()->dispatch(new PolicyMessage('s2'));
        $this->businessConnection()->executeStatement('UPDATE messenger_messages SET headers = ? WHERE queue_name = ?', [json_encode(['X-Message-Stamp-Vivace\MessengerInsightBundle\Stamp\UntrackedStamp' => '[{}]'] + $this->headers('pol_none')[0]), 'pol_none']);
        $this->consume(['pol_none']);
        self::assertSame(0, $this->policyRuns(['s2']), 'tampered signed message not handled');
    }

    /**
     * @param array<string, array<string, mixed>>        $overrides
     * @param array<string, array<string, mixed>|string> $transports
     * @param list<string>                               $routing
     * @param array<string, mixed>                       $insight
     */
    private function policyApp(array $overrides, array $transports, array $routing, array $insight = []): void
    {
        $this->bootApp([
            'messenger' => ['transports' => $transports, 'routing' => [PolicyMessage::class => $routing]],
            'insight' => ['transports' => ['overrides' => $overrides]] + $insight,
        ]);
    }

    private static function dsn(string $queue): string
    {
        return 'doctrine://default?queue_name='.$queue.'&auto_setup=true';
    }

    /**
     * @return list<string> stored rows of a queue as text (PHP bodies unescaped, headers as stored)
     */
    private function rows(string $queue): array
    {
        $rows = [];
        foreach ($this->businessConnection()->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ? ORDER BY id', [$queue]) as $row) {
            $rows[] = stripslashes((string) self::s($row, 'body'))."\n".(string) self::s($row, 'headers');
        }

        return $rows;
    }

    /**
     * @return list<array<string, string>>
     */
    private function headers(string $queue): array
    {
        $result = [];
        foreach ($this->businessConnection()->fetchFirstColumn('SELECT headers FROM messenger_messages WHERE queue_name = ? ORDER BY id', [$queue]) as $json) {
            $decoded = json_decode(\is_string($json) ? $json : '[]', true);
            $result[] = \is_array($decoded) ? self::stringMap($decoded) : [];
        }

        return $result;
    }

    /**
     * @return list<string> all stored rows, each without any Insight stamp or Insight header
     */
    private function assertRowsWithoutInsight(string $step, bool $expectRows = true): array
    {
        $rows = [];
        foreach ($this->businessConnection()->fetchAllAssociative('SELECT queue_name, body, headers FROM messenger_messages ORDER BY id') as $row) {
            $text = stripslashes((string) self::s($row, 'body'))."\n".(string) self::s($row, 'headers');
            self::assertStringNotContainsStringIgnoringCase(InsightNames::stampNamespace(), $text, $step.' ('.self::s($row, 'queue_name').')');
            self::assertStringNotContainsStringIgnoringCase('x-insight', $text, $step);
            self::assertStringNotContainsString('SECRET', $text, $step);
            $rows[] = $text;
        }
        if ($expectRows) {
            self::assertNotSame([], $rows, $step.': a stored row exists');
        }

        return $rows;
    }

    /**
     * @param array<string, string> $headers
     */
    private function insertRow(string $queue, string $body, array $headers): void
    {
        $now = new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC'));
        $this->businessConnection()->insert('messenger_messages', [
            'body' => $body,
            'headers' => json_encode($headers, \JSON_THROW_ON_ERROR),
            'queue_name' => $queue,
            'created_at' => $now,
            'available_at' => $now,
            'delivered_at' => null,
        ], ['created_at' => Types::DATETIME_IMMUTABLE, 'available_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function failedRetry(string $transport): void
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:failed:retry'));
        $tester->execute(['--force' => true, '--transport' => $transport]);
    }

    /**
     * @param list<string> $ids
     */
    private function policyRuns(array $ids): int
    {
        $runs = 0;
        foreach ($ids as $id) {
            $file = $this->stateDir().'/counter-'.hash('xxh3', 'runs:'.$id);
            $runs += is_file($file) ? (int) file_get_contents($file) : 0;
        }

        return $runs;
    }

    /**
     * @param array<mixed> $decoded
     *
     * @return array<string, string>
     */
    private static function stringMap(array $decoded): array
    {
        $result = [];
        foreach ($decoded as $name => $value) {
            if (\is_scalar($value)) {
                $result[(string) $name] = (string) $value;
            }
        }

        return $result;
    }
}
