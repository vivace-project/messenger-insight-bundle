<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PlainSyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;

/**
 * Interplay of the configuration switches with attributes and stamps (pairwise selection, not the full
 * cartesian product). Per combination: which of an async message (no attribute), a synchronous message without
 * attribute and a synchronous message with #[Tracked(sync: true)] are journalized, and whether payload and handler
 * results are captured.
 */
final class ConfigurationMatrixTest extends InsightTestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, array{async: int, plainSync: int, trackedSync: int}, bool}>
     */
    public static function combinations(): iterable
    {
        yield 'defaults' => [[], ['async' => 1, 'plainSync' => 0, 'trackedSync' => 1], false];
        yield 'kill switch with capture on' => [['enabled' => false, 'tracking' => ['capture_payload' => true, 'sync' => true]], ['async' => 0, 'plainSync' => 0, 'trackedSync' => 0], false];
        yield 'async off: attribute opt-in still wins for sync' => [['tracking' => ['async' => false]], ['async' => 0, 'plainSync' => 0, 'trackedSync' => 1], false];
        yield 'sync on' => [['tracking' => ['sync' => true]], ['async' => 1, 'plainSync' => 1, 'trackedSync' => 1], false];
        yield 'exclude the async class' => [['tracking' => ['exclude' => [AsyncMessage::class]]], ['async' => 0, 'plainSync' => 0, 'trackedSync' => 1], false];
        yield 'global capture on' => [['tracking' => ['capture_payload' => true, 'capture_handler_results' => true]], ['async' => 1, 'plainSync' => 0, 'trackedSync' => 1], true];
        yield 'async and sync off, capture on' => [['tracking' => ['async' => false, 'sync' => false, 'capture_payload' => true]], ['async' => 0, 'plainSync' => 0, 'trackedSync' => 1], false];
    }

    /**
     * @param array<string, mixed>                                $insight
     * @param array{async: int, plainSync: int, trackedSync: int} $expected
     */
    #[DataProvider('combinations')]
    public function testCombination(array $insight, array $expected, bool $captured): void
    {
        $this->bootApp(['insight' => $insight]);
        $this->bus()->dispatch(new AsyncMessage('cfg-async'));
        $this->consume(['async'], 1);
        $this->bus()->dispatch(new PlainSyncMessage('cfg-plain'));
        $trackedSync = $this->bus()->dispatch(new SyncMessage('cfg-tracked'));
        $rows = $this->executions();
        $count = static fn (string $class): int => \count(array_filter($rows, static fn (array $r): bool => $class === $r['message_class']));
        self::assertSame($expected, ['async' => $count(AsyncMessage::class), 'plainSync' => $count(PlainSyncMessage::class), 'trackedSync' => $count(SyncMessage::class)]);
        if (false === ($insight['enabled'] ?? true)) {
            self::assertNull($trackedSync->last(TraceStamp::class), 'kill switch: no Insight stamps');
        }
        foreach ($rows as $row) {
            if (AsyncMessage::class === $row['message_class']) {
                self::assertSame($captured, null !== $row['payload'], 'payload capture');
                self::assertSame($captured, \array_key_exists('result', self::a(self::a($row, 'handlers'), 0)), 'handler result capture');
            }
        }
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function loweredPayloadLimits(): iterable
    {
        yield '300 bytes: cut with marker' => [300, true];
        yield '64 bytes: not even "@class" fits, omitted' => [64, false];
    }

    #[DataProvider('loweredPayloadLimits')]
    public function testLoweredLimitsApplyIncludingMarks(int $limit, bool $stored): void
    {
        $this->bootApp(['insight' => ['tracking' => ['capture_payload' => true], 'limits' => ['payload_bytes' => $limit]]]);
        $this->bus()->dispatch(new AsyncMessage(str_repeat('long-id-', 60)));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        if (!$stored) {
            self::assertNull($row['payload'], 'omitted, never above the limit');

            return;
        }
        self::assertLessThanOrEqual($limit, \strlen((string) Normalizer::encode($row['payload'])));
        self::assertTrue(self::a($row, 'payload')[Normalizer::TRUNCATED] ?? false);
    }

    public function testDisabledCircuitBreakerKeepsTryingWithoutOpening(): void
    {
        $this->bootApp(['insight' => ['journal' => ['circuit_breaker' => ['enabled' => false]]]]);
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        for ($i = 1; $i <= 5; ++$i) {
            $this->bus()->dispatch(new SyncMessage('no-breaker-'.$i));
        }
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        self::assertSame(CircuitBreaker::CLOSED, $recorder->breaker()->state());
        self::assertSame(5, $recorder->journalErrors, 'every record attempted');
        self::assertSame(0, $recorder->breakerOpenDrops);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCombinations(): iterable
    {
        yield 'report limit above 256 KiB' => [['tracking' => ['report_max_bytes' => 262_145]]];
        yield 'payload limit above the decided maximum' => [['limits' => ['payload_bytes' => 65_537]]];
        yield 'two journal repetitions' => [['journal' => ['retry' => ['max_retries' => 2]]]];
        yield 'zero cooldown' => [['journal' => ['circuit_breaker' => ['cooldown' => 0]]]];
        yield 'zero read budget' => [['journal' => ['timeouts' => ['read' => 0]]]];
    }

    /**
     * @param array<string, mixed> $insight
     */
    #[DataProvider('invalidCombinations')]
    public function testInvalidConfigurationFailsAtContainerBuild(array $insight): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->bootApp(['insight' => $insight, 'no_schema' => true]);
    }
}
