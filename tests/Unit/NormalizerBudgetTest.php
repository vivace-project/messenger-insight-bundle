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
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Privacy\NullDataRedactor;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Budgets during the traversal,
 * final encoded sizes including every truncation mark, valid JSON and UTF-8, controlled omission at tiny limits,
 * cycles, non-normalizable values and failing application code (JsonSerializable, redactor).
 *
 * Proves [test-plan/TM-05, TM-20, TM-29]
 */
final class NormalizerBudgetTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): mixed}>
     */
    public static function inputs(): iterable
    {
        yield 'large flat list' => [static fn (): array => range(1, 300_000)];
        yield 'large flat map' => [static function (): array {
            $a = [];
            for ($i = 0; $i < 50_000; ++$i) {
                $a['k'.$i] = 'v'.$i;
            }

            return $a;
        }];
        yield 'very large string' => [static fn (): string => str_repeat('a', 5_000_000)];
        yield 'multibyte utf-8' => [static fn (): string => str_repeat('€ä日本', 200_000)];
        yield 'json escape expansion (6x)' => [static fn (): string => str_repeat("\x01\"\\", 300_000)];
        yield 'deep structure' => [static function (): array {
            $a = ['leaf'];
            for ($i = 0; $i < 2_000; ++$i) {
                $a = ['n' => $a, 'pad' => str_repeat('p', 50)];
            }

            return $a;
        }];
        yield 'cyclic array (reference)' => [static function (): array {
            $a = ['name' => 'loop'];
            $a['self'] = &$a;

            return $a;
        }];
        yield 'cyclic objects' => [static function (): object {
            $a = new \stdClass();
            $b = new \stdClass();
            $a->b = $b;
            $b->a = $a;
            $a->items = range(1, 10_000);

            return $a;
        }];
        yield 'mixed list of objects' => [static fn (): array => array_fill(0, 20_000, new \DateTimeImmutable('2026-12-01 10:00:00.123'))];
        yield 'invalid utf-8' => [static fn (): string => "\xC3\x28".str_repeat('x', 100_000)];
        yield 'resource and closure' => [static fn (): array => ['stream' => fopen('php://memory', 'r'), 'fn' => static fn (): int => 1, 'inf' => \INF]];
    }

    /**
     * @param \Closure(): mixed $factory
     */
    #[DataProvider('inputs')]
    public function testFinalEncodedSizeIncludingMarksAtEveryLimit(\Closure $factory): void
    {
        $value = $factory();
        foreach ([0, 1, 2, 5, 12, 19, 20, 33, 64, 100, 257, 1024, 16384, 65536] as $limit) {
            [$result, $truncated] = Normalizer::normalize($value, 3, $limit);
            $encoded = Normalizer::encode($result);
            self::assertNotNull($encoded);
            self::assertLessThanOrEqual($limit, null === $result ? 0 : \strlen($encoded), "limit $limit");
            self::assertTrue(mb_check_encoding($encoded, 'UTF-8'));
            self::assertSame($result, json_decode($encoded, true), 'valid JSON, lossless round trip of the normalized value');
            if (null === $result && 0 === $limit) {
                self::assertTrue($truncated, 'nothing fits: omitted');
            }
            [$document, $documentTruncated] = Normalizer::normalizeDocument($value, 3, $limit);
            if (null !== $document) {
                self::assertLessThanOrEqual($limit, \strlen((string) Normalizer::encode($document)), "document limit $limit");
                if ($documentTruncated && !array_is_list($document)) {
                    self::assertTrue($document[Normalizer::TRUNCATED] ?? false, 'root mark of a cut document');
                }
            }
        }
    }

    public function testTruncationIsMarkedPerType(): void
    {
        [$list] = Normalizer::normalize(range(1, 1000), 3, 100);
        \assert(\is_array($list));
        self::assertSame([Normalizer::TRUNCATED => true], $list[\count($list) - 1]);
        [$map] = Normalizer::normalize(['a' => str_repeat('x', 50), 'b' => str_repeat('y', 50), 'c' => 1], 3, 80);
        \assert(\is_array($map));
        self::assertTrue($map[Normalizer::TRUNCATED]);
        [$string, $cut] = Normalizer::normalize(str_repeat('€', 100), 3, 20);
        self::assertTrue($cut);
        self::assertIsString($string);
        self::assertStringEndsWith('...', $string);
        self::assertLessThanOrEqual(20, \strlen((string) Normalizer::encode($string)));
        [$escaped] = Normalizer::normalize(str_repeat("\x01", 1000), 3, 64);
        self::assertIsString($escaped);
        self::assertStringEndsWith('...', $escaped);
        self::assertGreaterThan(5, mb_strlen($escaped), 'escape expansion shrinks the cut, it does not give up');
        [$deep] = Normalizer::normalize([[[['x']]]], 2, 1000);
        self::assertSame([[[Normalizer::TRUNCATED => 'depth', '@type' => 'array', 'count' => 1]]], $deep);
    }

    public function testCyclesAndUnnormalizableValues(): void
    {
        $a = new \stdClass();
        $a->self = $a;
        [$result] = Normalizer::normalize($a, 5, 1000);
        self::assertSame(['@class' => \stdClass::class, 'self' => ['@ref' => 'cycle', '@class' => \stdClass::class]], $result);
        $failing = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('SECRET application failure');
            }
        };
        [$result] = Normalizer::normalize(['x' => $failing], 3, 1000);
        self::assertIsArray($result);
        self::assertIsArray($result['x'] ?? null);
        self::assertSame('unnormalizable', $result['x']['@type'] ?? null);
        self::assertStringNotContainsString('SECRET', (string) Normalizer::encode($result));
        $stream = fopen('php://memory', 'r');
        [$result] = Normalizer::normalize([$stream, static fn (): null => null, (static fn (): \Generator => yield 1)()], 3, 1000);
        self::assertSame([['@type' => 'resource (stream)'], ['@type' => 'Closure'], ['@type' => 'Generator']], $result);
    }

    public function testStackArgumentsReachNeitherTheRedactorNorTheResult(): void
    {
        $previous = (string) \ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $thrower = static fn (string $secret): \RuntimeException => new \RuntimeException('failure');
            $exception = $thrower('SECRET-argument');
            self::assertStringContainsString('SECRET-argument', var_export($exception->getTrace()[0]['args'] ?? null, true), 'precondition: the trace carries arguments');
            $seen = new \ArrayObject();
            $capture = new CaptureService(new Redaction(new class($seen) implements DataRedactorInterface {
                /** @param \ArrayObject<int, mixed> $seen */
                public function __construct(private readonly \ArrayObject $seen)
                {
                }

                public function redact(mixed $data, CaptureContext $context): mixed
                {
                    $this->seen->append($data);

                    return $data;
                }
            }), new Limits());
            $error = $capture->error($exception, new CaptureContext(CaptureType::Exception, 'App\\M'));
            self::assertStringNotContainsString('SECRET', var_export($seen->getArrayCopy(), true), 'no arguments to the redactor (audit mutation 22a)');
            self::assertStringNotContainsString('SECRET', (string) Normalizer::encode($error), 'no arguments in the result (audit mutation 22b)');
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testDepthLimitAlsoForNonCyclicObjectGraphs(): void
    {
        $a = new \stdClass();
        $a->b = new \stdClass();
        $a->b->c = new \stdClass();
        $a->b->c->d = 'deep';
        [$value, $truncated] = Normalizer::normalize($a, 2, 65536);
        self::assertTrue($truncated);
        self::assertSame(['@class' => \stdClass::class, 'b' => ['@class' => \stdClass::class, 'c' => [Normalizer::TRUNCATED => 'depth', '@class' => \stdClass::class]]], $value, 'audit mutation 17b');
    }

    public function testTraversalStopsAtTheBudget(): void
    {
        $visited = 0;
        $generator = new class($visited) implements \JsonSerializable {
            public function __construct(private int &$visited)
            {
            }

            public function jsonSerialize(): mixed
            {
                ++$this->visited;

                return 'x';
            }
        };
        [$result, $truncated] = Normalizer::normalize(array_fill(0, 100_000, $generator), 3, 1024);
        self::assertTrue($truncated);
        self::assertLessThan(300, $visited, 'entries after the exhausted budget are not visited');
        self::assertIsArray($result);
    }

    /**
     * Capture limits of payload, handler result, error text and details hold including their marks; a failing
     * redactor never leads to raw data.
     */
    public function testCaptureLimitsIncludeEveryMark(): void
    {
        $limits = new Limits(payloadBytes: 300, handlerResultBytes: 120, errorMessageBytes: 40);
        $capture = new CaptureService(new Redaction(new NullDataRedactor()), $limits);
        $context = new CaptureContext(CaptureType::Payload, 'App\\M');
        $payload = $capture->payload((object) ['items' => range(1, 500), 'name' => str_repeat('n', 400)], $context);
        self::assertNotNull($payload);
        self::assertLessThanOrEqual(300, \strlen((string) Normalizer::encode($payload)));
        self::assertTrue($payload[Normalizer::TRUNCATED]);
        $scalar = $capture->payload((object) [], $context);
        self::assertSame(['@class' => \stdClass::class], $scalar);
        $tiny = new CaptureService(new Redaction(new NullDataRedactor()), new Limits(payloadBytes: 10));
        self::assertNull($tiny->payload((object) ['a' => 1], $context), 'not even a marked document fits: omitted');
        self::assertSame(1, $tiny->omitted);
        $result = $capture->handlerResult(str_repeat('r', 1000), new CaptureContext(CaptureType::HandlerResult, 'App\\M'));
        self::assertNotNull($result);
        self::assertTrue($result['truncated']);
        self::assertLessThanOrEqual(120, \strlen((string) Normalizer::encode($result['value'])));
        $error = $capture->error(new \RuntimeException(str_repeat('€', 100)), new CaptureContext(CaptureType::Exception, 'App\\M'));
        self::assertLessThanOrEqual(40, \strlen((string) $error['message']));
        self::assertStringEndsWith('...', (string) $error['message']);
        self::assertTrue(mb_check_encoding((string) $error['message'], 'UTF-8'));
        self::assertLessThanOrEqual(32768, \strlen((string) Normalizer::encode($error['details'])));

        $throwing = new CaptureService(new Redaction(new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                throw new \RuntimeException('redactor down');
            }
        }), $limits);
        self::assertNull($throwing->payload((object) ['secret' => 'SECRET'], $context));
        self::assertNull($throwing->handlerResult('SECRET', new CaptureContext(CaptureType::HandlerResult, 'App\\M')));
        $error = $throwing->error(new \RuntimeException('SECRET message'), new CaptureContext(CaptureType::Exception, 'App\\M'));
        self::assertSame(['class' => \RuntimeException::class, 'message' => null, 'details' => ['redaction_failed' => true]], $error);
    }

    /**
     * Payload first, then handler results (marked), otherwise not published; the encoded report incl. all
     * metadata and marks never exceeds the limit.
     */
    public function testReportReductionOrderAndFinalSize(): void
    {
        $decision = new TrackingDecision(true, true, true, false);
        $make = static function (int $payloadBytes, int $resultBytes, int $handlers = 1) use ($decision): DeliveryContext {
            $delivery = new DeliveryContext('d-report', 'async', Time::nowMs(), null, 1, $decision);
            $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\M', 'async', null, null, 1, hrtime(true), $decision);
            $context->handlerStarted = true;
            $context->payload = ['data' => str_repeat('p', $payloadBytes)];
            for ($i = 0; $i < $handlers; ++$i) {
                $context->handlers[] = ['name' => 'App\\H'.$i.'::__invoke', 'status' => 'success', 'run_ms' => 1.0, 'result' => str_repeat('r', $resultBytes)];
            }
            $delivery->execution = $context;
            $delivery->claimed = true;

            return $delivery;
        };
        $full = ExecutionReport::fromDelivery($make(1000, 1000), 20_000);
        self::assertNotNull($full);
        self::assertFalse($full->truncated);
        $withoutPayload = ExecutionReport::fromDelivery($make(30_000, 1000), 20_000);
        self::assertNotNull($withoutPayload);
        self::assertTrue($withoutPayload->truncated);
        self::assertSame([Normalizer::TRUNCATED => 'report_size'], $withoutPayload->execution['payload'] ?? null);
        self::assertArrayHasKey('result', self::firstHandler($withoutPayload));
        $withoutResults = ExecutionReport::fromDelivery($make(30_000, 30_000), 20_000);
        self::assertNotNull($withoutResults);
        self::assertSame(['name' => 'App\\H0::__invoke', 'status' => 'success', 'run_ms' => 1.0, 'result_truncated' => true], self::firstHandler($withoutResults));
        foreach ([$full, $withoutPayload, $withoutResults] as $report) {
            self::assertLessThanOrEqual(20_000, \strlen((string) Normalizer::encode($report->toArray())));
        }
        self::assertNull(ExecutionReport::fromDelivery($make(10, 10, 64), 2_000), 'still too large: not published (counted by the caller)');
    }

    /**
     * @return array<mixed>
     */
    private static function firstHandler(ExecutionReport $report): array
    {
        $handlers = $report->execution['handlers'] ?? null;
        self::assertIsArray($handlers);
        self::assertIsArray($handlers[0] ?? null);

        return $handlers[0];
    }
}
