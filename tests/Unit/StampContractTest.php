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
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Stamp\PropagatedStampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\ExecutionContextStamp;
use Vivace\MessengerInsightBundle\Stamp\InsightStampInterface;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;
use Vivace\MessengerInsightBundle\Stamp\UntrackedStamp;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Stamp contract: marker interface, no propagation, NonSendable local
 * stamps, explicit compatible serialization with defaults, validation and ignored unknown fields.
 *
 * Proves [test-plan/TM-14]
 */
final class StampContractTest extends TestCase
{
    /**
     * @return iterable<string, array{object}>
     */
    public static function transportableStamps(): iterable
    {
        yield 'trace' => [new TraceStamp(Uuid::v7()->toRfc4122(), 1_764_000_000_123)];
        yield 'attempt' => [new AttemptStamp(3)];
        yield 'enqueue' => [new EnqueueStamp(1_764_000_000_456)];
        yield 'label' => [new LabelStamp('Rechnung 42')];
        yield 'tags' => [new TagsStamp('invoice', 'invoice:export')];
        yield 'tracked' => [new TrackedStamp(true)];
        yield 'untracked' => [new UntrackedStamp(true)];
        yield 'payload' => [new CapturePayloadStamp(false)];
        yield 'results' => [new CaptureHandlerResultsStamp(false)];
        yield 'imported metadata' => [new \Vivace\MessengerInsightBundle\Stamp\ImportedMetadataStamp('Rechnung', ['invoice'])];
    }

    #[DataProvider('transportableStamps')]
    public function testTransportableStampRoundTripsAndIsMarked(object $stamp): void
    {
        self::assertInstanceOf(InsightStampInterface::class, $stamp);
        self::assertNotInstanceOf(PropagatedStampInterface::class, $stamp, 'no automatic inheritance to child messages');
        self::assertNotInstanceOf(NonSendableStampInterface::class, $stamp);
        self::assertEquals($stamp, unserialize(serialize($stamp)));
    }

    public function testMissingFieldsGetDefaultsAndUnknownFieldsAreIgnored(): void
    {
        // synthetic predecessor/successor representations: no fields at all, plus an unknown future field
        $attempt = $this->fromData(AttemptStamp::class, ['future' => 'x']);
        self::assertSame(0, $attempt->attempt);
        self::assertFalse($attempt->isValid(), 'invalid attempts are ignored by the tracking, never trusted');
        $tracked = $this->fromData(TrackedStamp::class, ['unknown' => true]);
        self::assertFalse($tracked->sync);
        $payload = $this->fromData(CapturePayloadStamp::class, []);
        self::assertFalse($payload->enabled, 'a capture stamp without a valid "enabled" is no opt-in (privacy by default)');
        $trace = $this->fromData(TraceStamp::class, ['trace_id' => 'not-a-uuid', 'dispatched_at_ms' => -5]);
        self::assertFalse($trace->isValid());
        self::assertNull($trace->dispatchedAtMs);
        $tags = $this->fromData(TagsStamp::class, ['tags' => ['a', 7, null, 'b']]);
        self::assertSame(['a', 'b'], $tags->tags);
        $enqueue = $this->fromData(EnqueueStamp::class, ['queued_at_ms' => 'yesterday']);
        self::assertFalse($enqueue->isValid());
        // the imported metadata stamp tolerates a missing or damaged representation
        $imported = $this->fromData(\Vivace\MessengerInsightBundle\Stamp\ImportedMetadataStamp::class, ['label' => ['x'], 'tags' => ['a', 1], 'future' => 1]);
        self::assertSame([null, ['a']], [$imported->label, $imported->tags]);
    }

    public function testAttemptBounds(): void
    {
        // the former bound 999 999 999 (interop import range) is no native limit any more
        self::assertTrue((new AttemptStamp(1))->isValid());
        self::assertTrue((new AttemptStamp(999_999_999))->isValid());
        self::assertTrue((new AttemptStamp(1_000_000_000))->isValid());
        self::assertTrue((new AttemptStamp(2_147_483_647))->isValid());
        self::assertFalse((new AttemptStamp(0))->isValid());
        self::assertFalse((new AttemptStamp(2_147_483_648))->isValid());
    }

    public function testLocalStampsAreNonSendableAndDroppedByTheTransportSerializer(): void
    {
        $delivery = new DeliveryContext('d1', 'async', 1, null, 1, new TrackingDecision(true, false, false, false));
        $local = [new DeliveryStamp($delivery)];
        foreach ([DeliveryStamp::class, ExecutionContextStamp::class] as $class) {
            $interfaces = class_implements($class);
            self::assertContains(NonSendableStampInterface::class, $interfaces);
            self::assertContains(InsightStampInterface::class, $interfaces);
        }
        $serializer = new PhpSerializer();
        $envelope = new Envelope(new \stdClass(), [...$local, new AttemptStamp(2)]);
        $decoded = $serializer->decode($serializer->encode($envelope));
        self::assertNull($decoded->last(DeliveryStamp::class), 'no local report/context persistence in the transport');
        self::assertSame(2, $decoded->last(AttemptStamp::class)?->attempt);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $data
     *
     * @return T
     */
    private function fromData(string $class, array $data): object
    {
        $object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        \assert(method_exists($object, '__unserialize'));
        $object->__unserialize($data);

        return $object;
    }
}
