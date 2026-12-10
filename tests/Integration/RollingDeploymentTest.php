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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;

/**
 * Synthetic rolling deployment: messages that a predecessor wrote (fewer stamp fields, no representation version) and
 * that a successor wrote (additional unknown fields and headers) are consumed by the current version with a real worker
 * on Doctrine transports: the PHP and the Symfony serializer (native), interop and none. The business message stays
 * unchanged and is handled exactly once; valid Insight data is taken over, invalid data is ignored, never trusted.
 * The representation of version 1.0 is pinned in a fixture, so that every later change is a deliberate one and later
 * versions can be checked against it.
 *
 * Proves [test-plan/TM-94]
 */
final class RollingDeploymentTest extends InsightTestCase
{
    private const string TRACE = '0190a5d0-ac96-774b-bcce-b302099a8057';
    private const string FIXTURE = __DIR__.'/../Fixtures/rolling-deployment-0.9.json';

    public function testThePhpSerializerTakesOverPredecessorAndSuccessorStamps(): void
    {
        $this->app(['rd_php' => ['dsn' => self::dsn('rd_php')]]);
        $envelope = new Envelope(new PolicyMessage('php-1'), [new TraceStamp(self::TRACE, 1_764_000_000_123), new LabelStamp('Rechnung'), new TagsStamp('billing')]);
        $body = serialize($envelope);
        // predecessor: no representation version, no dispatch time; successor: a newer version and an unknown field
        $body = str_replace(serialize(new TraceStamp(self::TRACE, 1_764_000_000_123)), self::object(TraceStamp::class, ['trace_id' => self::TRACE]), $body);
        $body = str_replace(serialize(new LabelStamp('Rechnung')), self::object(LabelStamp::class, ['v' => 2, 'label' => 'Rechnung', 'future' => ['x' => 1]]), $body);
        self::assertStringNotContainsString('dispatched_at_ms', $body, 'the predecessor representation is in the row');
        self::assertStringContainsString('s:6:"future"', $body, 'the successor representation is in the row');
        $this->insertRow('rd_php', addslashes($body), []);

        $this->consume(['rd_php']);

        self::assertSame(1, $this->runs('php-1'), 'the business message is handled exactly once');
        $row = $this->executions()[0] ?? [];
        self::assertSame(['handled', self::TRACE, 'Rechnung'], [$row['outcome'] ?? null, $row['trace_id'] ?? null, $row['label'] ?? null], 'valid Insight data of both representations is taken over');
    }

    public function testTheSymfonySerializerTakesOverCompatibleRepresentations(): void
    {
        $this->app(['rd_json' => ['dsn' => self::dsn('rd_json'), 'serializer' => 'messenger.transport.symfony_serializer']]);
        $encoded = Serializer::create()->encode(new Envelope(new PolicyMessage('json-1')));
        $headers = ($encoded['headers'] ?? []) + [
            // predecessor: no dispatch time and no derived "valid" entry; successor: an unknown additional field
            'X-Message-Stamp-'.TraceStamp::class => '[{"traceId":"'.self::TRACE.'"}]',
            'X-Message-Stamp-'.LabelStamp::class => '[{"label":"Rechnung","futureField":{"a":1}}]',
        ];
        $this->insertRow('rd_json', $encoded['body'], $headers);

        $this->consume(['rd_json']);

        self::assertSame(1, $this->runs('json-1'));
        $row = $this->executions()[0] ?? [];
        self::assertSame(['handled', self::TRACE, 'Rechnung'], [$row['outcome'] ?? null, $row['trace_id'] ?? null, $row['label'] ?? null]);
    }

    public function testInteropTakesOverVersion1HeadersAndIgnoresUnknownOrDamagedOnes(): void
    {
        $this->app(
            ['rd_interop' => ['dsn' => self::dsn('rd_interop'), 'serializer' => 'messenger.transport.interop_serializer']],
            ['rd_interop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true]]],
        );
        $body = static fn (string $id): string => '{"id":"'.$id.'","failTimes":0,"dispatchChild":false,"sleepMs":0,"writeBusinessRow":false}';
        $type = ['type' => PolicyMessage::class, 'Content-Type' => 'application/json'];
        // a successor adds a header; optional label and tag headers are missing
        $this->insertRow('rd_interop', $body('interop-1'), $type + ['x-insight-trace-id' => self::TRACE, 'x-insight-attempt' => '1', 'x-insight-future-field' => 'x']);
        // damaged values are ignored, never trusted
        $this->insertRow('rd_interop', $body('interop-2'), $type + ['x-insight-trace-id' => 'not-a-uuid', 'x-insight-attempt' => 'many']);

        $this->consume(['rd_interop'], 2);

        self::assertSame([1, 1], [$this->runs('interop-1'), $this->runs('interop-2')]);
        $rows = $this->executions();
        self::assertSame(['handled', self::TRACE, '2'], [$rows[0]['outcome'] ?? null, $rows[0]['trace_id'] ?? null, (string) self::scalar($rows[0]['attempt'] ?? null)], 'the header names the last attempt; this processing is the next one');
        self::assertSame('handled', $rows[1]['outcome'] ?? null);
        self::assertNotSame('not-a-uuid', $rows[1]['trace_id'] ?? null, 'a new trace instead of the damaged one');
    }

    public function testNoneStartsANewTraceForTheStampsOfAPredecessor(): void
    {
        // the predecessor wrote native Insight stamps; the transport is now a none boundary
        $this->app(['rd_none' => ['dsn' => self::dsn('rd_none')]], ['rd_none' => ['stamp_mode' => 'none']]);
        $encoded = (new PhpSerializer())->encode(new Envelope(new PolicyMessage('none-1'), [new TraceStamp(self::TRACE, 1_764_000_000_123), new AttemptStamp(3), new LabelStamp('Rechnung')]));
        $this->insertRow('rd_none', $encoded['body'], $encoded['headers'] ?? []);

        $this->consume(['rd_none']);

        self::assertSame(1, $this->runs('none-1'));
        $row = $this->executions()[0] ?? [];
        self::assertSame('handled', $row['outcome'] ?? null);
        self::assertNotSame(self::TRACE, $row['trace_id'] ?? null, 'no Insight data crosses a none boundary');
        self::assertSame(['1', null], [(string) self::scalar($row['attempt'] ?? null), $row['label'] ?? null]);
    }

    public function testTheRepresentationOfVersion09IsPinned(): void
    {
        $envelope = new Envelope(new PolicyMessage('pinned-1'), [
            new TraceStamp(self::TRACE, 1_764_000_000_123), new AttemptStamp(2), new EnqueueStamp(1_764_000_000_456),
            new LabelStamp('Rechnung 42'), new TagsStamp('billing', 'billing:invoice'), new TrackedStamp(true), new CapturePayloadStamp(false),
        ]);
        $json = Serializer::create()->encode($envelope);
        $current = [
            'php_serializer_body' => (new PhpSerializer())->encode($envelope)['body'],
            'symfony_serializer_headers' => array_filter($json['headers'] ?? [], static fn (string $name): bool => str_contains($name, 'MessengerInsight'), \ARRAY_FILTER_USE_KEY),
        ];
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($fixture));
        self::assertSame($fixture['representation'] ?? null, $current, 'a change of the stamp representation must be deliberate and compatible (additive, new fields with defaults)');

        // the pinned representation itself decodes with the current classes (it stays when a later version changes
        // the representation deliberately)
        $pinned = \is_array($fixture['representation'] ?? null) ? $fixture['representation'] : [];
        $body = \is_string($pinned['php_serializer_body'] ?? null) ? $pinned['php_serializer_body'] : '';
        $php = (new PhpSerializer())->decode(['body' => $body]);
        self::assertEquals($envelope->all(), $php->withoutAll(\Symfony\Component\Messenger\Stamp\SerializedMessageStamp::class)->all());
        /** @var array<string, string> $headers */
        $headers = \is_array($pinned['symfony_serializer_headers'] ?? null) ? $pinned['symfony_serializer_headers'] : [];
        $decoded = Serializer::create()->decode(['body' => $json['body'], 'headers' => ['type' => PolicyMessage::class] + $headers]);
        self::assertEquals(TraceStamp::lastValid($envelope), TraceStamp::lastValid($decoded));
        self::assertEquals($envelope->last(LabelStamp::class), $decoded->last(LabelStamp::class));
    }

    /**
     * @param array<string, mixed>                $transports
     * @param array<string, array<string, mixed>> $overrides
     */
    private function app(array $transports, array $overrides = []): void
    {
        $this->bootApp([
            'messenger' => ['transports' => $transports, 'routing' => [PolicyMessage::class => array_keys($transports)]],
            'insight' => ['workers' => ['enabled' => false], 'transports' => ['overrides' => $overrides]],
        ]);
    }

    private static function dsn(string $queue): string
    {
        return 'doctrine://default?queue_name='.$queue.'&auto_setup=true';
    }

    /**
     * The serialized form of an object with __unserialize() and the given data (a representation of another version).
     *
     * @param array<string, mixed> $data
     */
    private static function object(string $class, array $data): string
    {
        $array = serialize($data);

        return \sprintf('O:%d:"%s":%d:%s', \strlen($class), $class, \count($data), substr($array, strpos($array, '{') ?: 0));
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

    private function runs(string $id): int
    {
        $file = $this->stateDir().'/counter-'.hash('xxh3', 'runs:'.$id);

        return is_file($file) ? (int) file_get_contents($file) : 0;
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        return \is_scalar($value) ? $value : null;
    }
}
