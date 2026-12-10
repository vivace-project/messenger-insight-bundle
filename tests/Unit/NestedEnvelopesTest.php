<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\ChainStamp;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MaskingRedactor;
use Vivace\MessengerInsightBundle\Transport\InsightHeaders;
use Vivace\MessengerInsightBundle\Transport\NestedEnvelopeCycleException;
use Vivace\MessengerInsightBundle\Transport\StampPolicySerializer;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;
use Vivace\MessengerInsightBundle\Transport\TransportRedaction;

/**
 * Envelopes nested in native ChainStamp / DispatchOnFailureStamp are handled at any depth
 * (no depth cut that lets Insight stamps cross a none boundary or skip the transport redaction); native follow-up
 * messages and the chain/failure structure stay; cyclic structures (only possible through manipulated deserialization)
 * are rejected as a decoding failure; shared nested envelopes are processed once (no exponential work).
 */
final class NestedEnvelopesTest extends TestCase
{
    private const int DEPTH = 24; // beyond the former limit of 16

    public function testTheStampNamespaceOfTheNegativeChecksOccursInTheEncodingOfANativeTransport(): void
    {
        // the "no Insight stamp" checks of the stamp policy tests search this namespace; it must match real encodings
        self::assertSame(LabelStamp::class, InsightNames::stampNamespace().'\LabelStamp');
        $encoded = (new PhpSerializer())->encode(new Envelope(new PolicyMessage('n1'), [new LabelStamp('label')])); // a native transport keeps the serializer
        self::assertStringContainsString(InsightNames::stampNamespace().'\LabelStamp', stripslashes($encoded['body']));
    }

    public function testNoneRemovesInsightStampsBeyondTheFormerDepthLimitAndKeepsEveryFollowUpMessage(): void
    {
        $encoded = (new StampPolicySerializer(new PhpSerializer(), 'none'))->encode(self::deep(self::DEPTH));
        $body = stripslashes($encoded['body']);
        self::assertSame(0, substr_count($body, InsightNames::stampNamespace()), 'none: nothing Insight-owned at any depth');
        self::assertSame(0, substr_count($body, 'SECRET'));
        $decoded = (new PhpSerializer())->decode($encoded);
        self::assertSame(range(0, self::DEPTH), self::chainIds($decoded), 'every native follow-up message and the chain order stay');
        self::assertSame(self::DEPTH, self::failureCount($decoded), 'every on-failure message stays');
    }

    public function testTheTransportRedactionReachesEveryDepth(): void
    {
        $redaction = new TransportRedaction(new Redaction(new MaskingRedactor()), new Limits(), new TransportDiagnostics());
        $redacted = $redaction->apply(self::deep(self::DEPTH));
        $body = stripslashes((new PhpSerializer())->encode($redacted)['body']);
        self::assertSame(0, substr_count($body, 'SECRET'), 'transport redaction at any depth');
        $labels = [];
        for ($current = $redacted; null !== $current;) {
            $labels[] = $current->last(LabelStamp::class)?->label;
            $next = $current->last(ChainStamp::class)?->getMessages()[0] ?? null;
            $current = $next instanceof Envelope ? $next : null;
        }
        self::assertSame(array_map(static fn (int $i): string => 'label L'.$i.' ***', range(0, self::DEPTH)), $labels, 'every nested label redacted, none dropped');
        self::assertSame(0, substr_count($body, 'retry:manual'));
    }

    public function testACyclicStructureIsRejectedAsADecodingFailure(): void
    {
        $outer = new Envelope(new PolicyMessage('cycle'), [new LabelStamp('SECRET-cycle')]);
        $chain = new ChainStamp(new Envelope(new PolicyMessage('next')));
        $cyclic = $outer->with($chain);
        (new \ReflectionProperty(ChainStamp::class, 'messages'))->setValue($chain, [$cyclic]); // as unserialize references could
        try {
            InsightHeaders::withoutInsightStamps($cyclic);
            self::fail('a cycle is never followed endlessly');
        } catch (NestedEnvelopeCycleException) {
        }
        $inner = new class($cyclic) implements SerializerInterface {
            public function __construct(private readonly Envelope $decoded)
            {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return $this->decoded;
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => ''];
            }
        };
        $result = (new StampPolicySerializer($inner, 'none'))->decode(['body' => 'manipulated', 'headers' => []]);
        self::assertInstanceOf(MessageDecodingFailedException::class, $result->getMessage(), 'native decoding failure handling, no Insight stamp passes');
    }

    public function testSharedNestedEnvelopesAreProcessedOnce(): void
    {
        $node = new Envelope(new PolicyMessage('leaf'), [new LabelStamp('SECRET-leaf')]);
        for ($i = 0; $i < 40; ++$i) { // every level references the next one twice: 2^40 paths, 40 distinct envelopes
            $node = new Envelope(new PolicyMessage('n'.$i), [new ChainStamp($node, $node)]);
        }
        $start = hrtime(true);
        $clean = InsightHeaders::withoutInsightStamps($node);
        self::assertLessThan(2_000_000_000, hrtime(true) - $start, 'linear in the distinct envelopes');
        self::assertSame(0, substr_count(serialize($clean), 'SECRET'));
    }

    private static function deep(int $depth): Envelope
    {
        $envelope = new Envelope(new PolicyMessage((string) $depth), [new LabelStamp('label L'.$depth.' SECRET-x'), new TagsStamp('billing', 'retry:manual'), new TraceStamp('01a2383b-9688-7001-9477-401f8629b26a', null)]);
        for ($i = $depth - 1; $i >= 0; --$i) {
            $failure = new Envelope(new PolicyMessage('f'.$i), [new LabelStamp('failure SECRET-f')]);
            $envelope = new Envelope(new PolicyMessage((string) $i), [new LabelStamp('label L'.$i.' SECRET-x'), new ChainStamp($envelope), new DispatchOnFailureStamp($failure)]);
        }

        return $envelope;
    }

    private static function failureCount(Envelope $envelope): int
    {
        $count = 0;
        for ($current = $envelope; null !== $current;) {
            $count += \count($current->all(DispatchOnFailureStamp::class));
            $next = $current->last(ChainStamp::class)?->getMessages()[0] ?? null;
            $current = $next instanceof Envelope ? $next : null;
        }

        return $count;
    }

    /**
     * @return list<int>
     */
    private static function chainIds(Envelope $envelope): array
    {
        $ids = [];
        for ($current = $envelope; null !== $current;) {
            $message = $current->getMessage();
            \assert($message instanceof PolicyMessage);
            $ids[] = (int) $message->id;
            $next = $current->last(ChainStamp::class)?->getMessages()[0] ?? null;
            $current = $next instanceof Envelope ? $next : null;
        }

        return $ids;
    }
}
