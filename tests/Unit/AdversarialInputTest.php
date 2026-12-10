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
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Integration\NativeMessageMetadata;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;

/**
 * Adversarial inputs on the capture and metadata paths and in serialized stamps. No raw data as a
 * fallback, no exception into the processing, limits kept.
 */
final class AdversarialInputTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): mixed, ?array<mixed>}>
     */
    public static function unexpectedRedactorResults(): iterable
    {
        // type hints are maps themselves and are not wrapped; scalars are wrapped as {"value": ...}
        yield 'string instead of a structure' => [static fn (): mixed => 'redacted text', ['value' => 'redacted text']];
        yield 'integer' => [static fn (): mixed => \PHP_INT_MAX, ['value' => \PHP_INT_MAX]];
        yield 'null' => [static fn (): mixed => null, null];
        yield 'resource' => [static fn (): mixed => fopen('php://memory', 'r'), ['@type' => 'resource (stream)']];
        yield 'closure' => [static fn (): mixed => static fn (): string => 'SECRET', ['@type' => 'Closure']];
        yield 'object whose jsonSerialize throws' => [static fn (): mixed => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('SECRET in exception');
            }
        }, null];
        yield 'invalid UTF-8 string' => [static fn (): mixed => "SECRET\xFF", ['@type' => 'binary', 'bytes' => 7]];
    }

    /**
     * @param \Closure(): mixed $result
     * @param array<mixed>|null $expected
     */
    #[DataProvider('unexpectedRedactorResults')]
    public function testUnexpectedRedactorResultsForThePayload(\Closure $result, ?array $expected): void
    {
        $capture = new CaptureService(new Redaction(self::redactor($result)), new Limits());
        $payload = $capture->payload(new \stdClass(), new CaptureContext(CaptureType::Payload, 'App\\M'));
        if (null === $expected) {
            self::assertTrue(null === $payload || '@class' === array_key_first($payload), 'nothing or a type hint, never raw data');
        } else {
            self::assertSame($expected, $payload);
        }
        self::assertStringNotContainsString('SECRET', (string) Normalizer::encode($payload));
    }

    public function testUnexpectedRedactorResultsForLabelTagsAndErrors(): void
    {
        $resolver = new MetadataResolver(new Redaction(self::redactor(static fn (): mixed => ['SECRET'])), new Limits(), new NativeMessageMetadata());
        $result = $resolver->resolve(new Envelope(new \stdClass(), [new LabelStamp('SECRET label'), new TagsStamp('ok')]), null, null);
        self::assertNull($result['label'], 'label redactor returned no string: no label');
        self::assertSame([], $result['tags'], 'tags redactor returned an invalid tag list: invalid entries rejected');
        $resolver = new MetadataResolver(new Redaction(self::redactor(static fn (): mixed => 42)), new Limits(), new NativeMessageMetadata());
        self::assertSame(['label' => null, 'tags' => []], $resolver->resolve(new Envelope(new \stdClass(), [new LabelStamp('SECRET'), new TagsStamp('ok')]), null, null));
        $capture = new CaptureService(new Redaction(self::redactor(static fn (): mixed => 'not an array')), new Limits());
        $error = $capture->error(new \RuntimeException('SECRET message'), new CaptureContext(CaptureType::Exception, 'App\\M'));
        self::assertSame(['class' => \RuntimeException::class, 'message' => null, 'details' => ['redaction_failed' => true]], $error);
    }

    public function testStringableLabelThatThrows(): void
    {
        $resolver = new MetadataResolver(new Redaction(self::redactor(static fn (mixed $d): mixed => $d)), new Limits(), new NativeMessageMetadata());
        $message = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('SECRET from __toString');
            }
        };
        self::assertNull($resolver->resolve(new Envelope($message), null, null)['label']);
        self::assertSame(1, $resolver->resolverFailures);
    }

    public function testControlCharactersStayValidJsonAndWithinTheLimit(): void
    {
        $value = ['note' => "line\n\ttab\x00nul\x1b[31mansi\u{202E}rtl"];
        [$result] = Normalizer::normalize($value, 3, 64);
        $encoded = (string) Normalizer::encode($result);
        self::assertLessThanOrEqual(64, \strlen($encoded));
        self::assertSame($result, json_decode($encoded, true));
    }

    /**
     * @return iterable<string, array{class-string, array<string, mixed>, \Closure(object): void}>
     */
    public static function serializedStamps(): iterable
    {
        yield 'unknown version, valid fields are read' => [AttemptStamp::class, ['v' => 99, 'attempt' => 3], static fn (object $s) => self::assertSame(3, $s instanceof AttemptStamp ? $s->attempt : null)];
        yield 'attempt as string' => [AttemptStamp::class, ['v' => 1, 'attempt' => '3'], static fn (object $s) => self::assertFalse($s instanceof AttemptStamp && $s->isValid())];
        yield 'attempt above the technical maximum' => [AttemptStamp::class, ['v' => 1, 'attempt' => \PHP_INT_MAX], static fn (object $s) => self::assertFalse($s instanceof AttemptStamp && $s->isValid())];
        yield 'missing attempt' => [AttemptStamp::class, [], static fn (object $s) => self::assertFalse($s instanceof AttemptStamp && $s->isValid())];
        yield 'invalid trace uuid' => [TraceStamp::class, ['v' => 1, 'trace_id' => "' OR 1=1 --", 'dispatched_at_ms' => 1], static fn (object $s) => self::assertFalse($s instanceof TraceStamp && $s->isValid())];
        yield 'negative dispatch time' => [TraceStamp::class, ['v' => 1, 'trace_id' => '01938c4e-0000-7000-8000-000000000001', 'dispatched_at_ms' => -5], static fn (object $s) => self::assertNull($s instanceof TraceStamp ? $s->dispatchedAtMs : 0)];
        yield 'enqueue time beyond 2^53' => [EnqueueStamp::class, ['v' => 1, 'queued_at_ms' => \PHP_INT_MAX], static fn (object $s) => self::assertFalse($s instanceof EnqueueStamp && $s->isValid())];
        yield 'label of wrong type' => [LabelStamp::class, ['v' => 1, 'label' => ['SECRET']], static fn (object $s) => self::assertSame('', $s instanceof LabelStamp ? $s->label : null)];
        yield 'tags with objects' => [TagsStamp::class, ['v' => 1, 'tags' => ['a', new \stdClass(), 5]], static fn (object $s) => self::assertSame(['a'], $s instanceof TagsStamp ? $s->tags : null)];
    }

    /**
     * @param class-string           $class
     * @param array<string, mixed>   $data
     * @param \Closure(object): void $check
     */
    #[DataProvider('serializedStamps')]
    public function testSerializedStampsNeverBreakDecoding(string $class, array $data, \Closure $check): void
    {
        $stamp = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        \assert(method_exists($stamp, '__unserialize'));
        $stamp->__unserialize($data);
        $check($stamp);
    }

    /**
     * @param \Closure(mixed): mixed $result
     */
    private static function redactor(\Closure $result): DataRedactorInterface
    {
        return new class($result) implements DataRedactorInterface {
            /**
             * @param \Closure(mixed): mixed $result
             */
            public function __construct(private readonly \Closure $result)
            {
            }

            public function redact(mixed $data, CaptureContext $context): mixed
            {
                return ($this->result)($data);
            }
        };
    }
}
