<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\LogThrottle;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Journal\RecordResult;
use Vivace\MessengerInsightBundle\Tests\Support\DbalTypes;
use Vivace\MessengerInsightBundle\Tests\Support\FaultyConnection;

/**
 * Every admitted half-open probe ends with a defined breaker transition (success, failure or
 * abandon), the connect is never repeated, and a long journal outage produces a bounded number of log entries with
 * complete counters. Controllable clock for
 * breaker and throttle; DBAL faults simulated (FaultyConnection), real server faults: the server suite.
 *
 * Proves [test-plan/TM-07]
 */
final class BreakerTransitionsTest extends TestCase
{
    private const int SECOND = 1_000_000_000;
    private Connection $connection;
    private string $file;
    private int $now = 0;
    private CircuitBreaker $breaker;
    /** @var \ArrayObject<int, array{string, string, array<string, mixed>}> */
    private \ArrayObject $logs;
    private bool $loggerThrows = false;

    protected function setUp(): void
    {
        FaultyConnection::reset();
        $this->file = sys_get_temp_dir().'/mi-breaker-'.bin2hex(random_bytes(4)).'.db';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file, 'wrapperClass' => FaultyConnection::class], DbalTypes::configuration());
        $this->connection->executeStatement(RecorderAndBreakerTest::TABLE_SQL);
        $this->breaker = new CircuitBreaker(true, 3, 30, fn (): int => $this->now);
        $this->logs = new \ArrayObject();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        @unlink($this->file);
    }

    /**
     * Probe outcomes per path: [plan, prepare, expected result, expected state after the probe, probe abandoned].
     *
     * @return iterable<string, array{list<string>, string, RecordResult, string, bool}>
     */
    public static function probePaths(): iterable
    {
        yield 'success closes' => [[], '', RecordResult::Inserted, CircuitBreaker::CLOSED, false];
        yield 'journal transaction: not performed' => [[], 'transaction', RecordResult::Dropped, CircuitBreaker::OPEN, true];
        yield 'local value conversion error: not performed' => [['conversion'], '', RecordResult::Dropped, CircuitBreaker::OPEN, true];
        yield 'unexpected exception: not attributable' => [['unexpected'], '', RecordResult::Dropped, CircuitBreaker::OPEN, true];
        yield 'server rejects values: journal answered' => [['data_error'], '', RecordResult::Dropped, CircuitBreaker::CLOSED, false];
        yield 'driver error: failure' => [['driver_error'], '', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'unverifiable conflict: failure' => [['unique'], 'fail_verification', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'verified own conflict: journal answered' => [['unique'], 'own_row', RecordResult::Duplicate, CircuitBreaker::CLOSED, false];
        yield 'failed reconnect after connection loss: failure' => [['lost_before'], 'fail_reconnect', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'failed connect: failure' => [[], 'fail_connect', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'exhausted repetition: failure' => [['deadlock', 'deadlock'], '', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'connection lost again during the probe: failure' => [['lost_before', 'lost_before'], '', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'connection lost once during the probe, repetition succeeds' => [['lost_before'], '', RecordResult::Verified, CircuitBreaker::CLOSED, false];
        yield 'logger throws during failure handling' => [['driver_error'], 'logger_throws', RecordResult::Dropped, CircuitBreaker::OPEN, false];
        yield 'logger throws during abandoned probe' => [[], 'transaction+logger_throws', RecordResult::Dropped, CircuitBreaker::OPEN, true];
    }

    /**
     * @param list<string> $plan
     */
    #[DataProvider('probePaths')]
    public function testEveryHalfOpenProbeEndsWithADefinedTransition(array $plan, string $prepare, RecordResult $expected, string $state, bool $abandoned): void
    {
        $recorder = $this->recorder();
        $record = $this->record();
        $this->open($recorder);
        $this->now += 31 * self::SECOND;
        if (str_contains($prepare, 'own_row')) {
            $this->connection->insert('messenger_execution', ExecutionRecorder::row($record)[0], ExecutionRecorder::row($record)[1]);
        }
        $this->loggerThrows = str_contains($prepare, 'logger_throws');
        FaultyConnection::$failVerification = 'fail_verification' === $prepare;
        FaultyConnection::$plan = $plan;
        if ('fail_reconnect' === $prepare) {
            FaultyConnection::$failConnects = 1;
        }
        if ('fail_connect' === $prepare) {
            $this->connection->close();
            FaultyConnection::$failConnects = 1;
        }
        if (str_contains($prepare, 'transaction')) {
            $this->connection->beginTransaction();
        }
        $openedAt = $this->breaker->opened;

        self::assertSame($expected, $recorder->record($record));
        self::assertSame($state, $this->breaker->state(), 'defined transition, never stuck half-open');
        self::assertSame($abandoned ? 1 : 0, $this->breaker->probesAbandoned);
        if (CircuitBreaker::OPEN === $state) {
            if ($abandoned) {
                self::assertSame($openedAt, $this->breaker->opened, 'abandoned probe: no new opening, no new cooldown');
            }
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->loggerThrows = false;
            FaultyConnection::reset();
            $this->now += ($abandoned ? 0 : 31) * self::SECOND; // abandoned: the next record is the next probe at once
            self::assertSame(RecordResult::Inserted, $recorder->record($this->record()), 'next probe possible and closes');
            self::assertSame(CircuitBreaker::CLOSED, $this->breaker->state());
        }
    }

    public function testFailedConnectAndFailedReconnectAreNeverRepeated(): void
    {
        $recorder = $this->recorder();
        $this->connection->close();
        FaultyConnection::$connectAttempts = 0; // the connect of setUp() is not part of the control
        FaultyConnection::$failConnects = 5;
        self::assertSame(RecordResult::Dropped, $recorder->record($this->record()));
        self::assertSame(1, FaultyConnection::$connectAttempts, 'one connect attempt per record, no repetition');
        self::assertSame(0, FaultyConnection::$journalInserts, 'no insert without connection');

        FaultyConnection::reset();
        $this->connection->getNativeConnection();
        FaultyConnection::$connectAttempts = 0;
        FaultyConnection::$plan = ['lost_before'];
        FaultyConnection::$failConnects = 5;
        self::assertSame(RecordResult::Dropped, $recorder->record($this->record()));
        self::assertSame(1, FaultyConnection::$connectAttempts, 'one reconnect after the connection loss');
        self::assertSame(1, FaultyConnection::$journalInserts, 'no repeated insert after a failed reconnect');
        self::assertSame('reconnect_failed', $this->lastContext('reason'));
    }

    /**
     * A long journal outage (breaker open for minutes, 20 000 dropped executions) is logged by transitions and
     * throttled drop entries, never once per dropped execution; every counter stays exact.
     */
    public function testLongOutageLogsBoundedEntriesWithExactCounters(): void
    {
        $recorder = $this->recorder();
        FaultyConnection::$plan = ['driver_error', 'driver_error', 'driver_error'];
        for ($i = 0; $i < 3; ++$i) {
            $recorder->record($this->record());
        }
        $results = [];
        for ($phase = 0; $phase < 2; ++$phase) {
            for ($i = 0; $i < 10_000; ++$i) {
                $this->now += 2_000_000; // 2 ms per message: 20 s per phase, within the cooldown
                $results[] = $recorder->record($this->record());
            }
            $this->now += 11 * self::SECOND;
            FaultyConnection::$plan = 0 === $phase ? ['driver_error'] : [];
            $results[] = $recorder->record($this->record()); // probe: fails after phase 0, succeeds after phase 1
        }
        $counts = array_count_values(array_map(static fn (RecordResult $r): string => $r->name, $results));
        fwrite(\STDERR, \sprintf("\n[measurement] outage: results %s, journal_dropped %d, breaker_open_drops %d, journal_errors %d, log entries %d, suppressed %d, messages %s\n", json_encode($counts), $recorder->journalDropped, $recorder->breakerOpenDrops, $recorder->journalErrors, \count($this->logs), $recorder->logEntries, json_encode(array_map(static fn (array $l): string => $l[0].': '.$l[1], $this->logs->getArrayCopy()))));
        self::assertSame(['BreakerOpen' => 20_000, 'Dropped' => 1, 'Inserted' => 1], $counts);
        self::assertSame(3 + 20_000 + 1, $recorder->journalDropped, 'every drop counted');
        self::assertSame(20_000, $recorder->breakerOpenDrops);
        self::assertSame(4, $recorder->journalErrors);
        self::assertSame(20_000, $this->breaker->skipped);
        self::assertSame(2, $this->breaker->opened);
        self::assertSame(1, $this->breaker->recoveries);
        self::assertSame(4, \count($this->logs), 'first drop entry, opened, probe failed, recovered');
        self::assertSame(['warning', 'error', 'error', 'warning'], array_column($this->logs->getArrayCopy(), 0));
        self::assertSame(10_000, $this->logContext(2, 'dropped_while_open'), 'aggregated breaker-open drops in the probe entry');
        self::assertSame(10_000, $this->logContext(3, 'dropped_while_open'));
        $all = json_encode($this->logs->getArrayCopy(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SECRET', $all);
    }

    public function testRepeatedIdenticalDropsAreThrottledAndSummarized(): void
    {
        $recorder = $this->recorder();
        $this->connection->beginTransaction(); // drop reason without breaker effect, repeated for every record
        for ($i = 0; $i < 1_000; ++$i) {
            $this->now += 10_000_000; // 10 s in total, within the 60 s window
            self::assertSame(RecordResult::Dropped, $recorder->record($this->record()));
        }
        self::assertCount(1, $this->logs);
        $this->now += 61 * self::SECOND;
        $recorder->record($this->record());
        $this->connection->rollBack();
        self::assertCount(2, $this->logs);
        self::assertSame(999, $this->logContext(1, 'suppressed_since_last_entry'));
        self::assertSame(1_001, $recorder->journalDropped);
        self::assertSame(CircuitBreaker::CLOSED, $this->breaker->state(), 'a local reason never opens the breaker');
    }

    public function testDriverMessagesWithValuesNeverReachTheFallbackLog(): void
    {
        $recorder = $this->recorder();
        FaultyConnection::$plan = ['driver_error_with_values'];
        self::assertSame(RecordResult::Dropped, $recorder->record($this->record()));
        self::assertSame(1, $recorder->journalDropped);
        self::assertCount(1, $this->logs);
        self::assertStringNotContainsString('SECRET', json_encode($this->logs->getArrayCopy(), \JSON_THROW_ON_ERROR), 'only class and code, never the driver text (audit mutation Z5)');
    }

    public function testThrottleMemoryIsBounded(): void
    {
        $throttle = new LogThrottle(60, 4, fn (): int => $this->now);
        foreach (['a', 'b', 'c', 'd', 'e'] as $key) {
            self::assertSame(0, $throttle->admit($key));
        }
        self::assertSame(0, $throttle->admit('a'), 'oldest key forgotten at the bound');
        self::assertNull($throttle->admit('e'));
        self::assertSame(1, $throttle->suppressed);
    }

    private function open(ExecutionRecorder $recorder): void
    {
        FaultyConnection::$plan = ['driver_error', 'driver_error', 'driver_error'];
        for ($i = 0; $i < 3; ++$i) {
            $recorder->record($this->record());
        }
        self::assertSame(CircuitBreaker::OPEN, $this->breaker->state());
        FaultyConnection::reset();
    }

    private function recorder(): ExecutionRecorder
    {
        $logs = $this->logs;
        $throws = fn (): bool => $this->loggerThrows;
        $logger = new class($logs, $throws) extends AbstractLogger {
            /**
             * @param \ArrayObject<int, array{string, string, array<string, mixed>}> $logs
             * @param \Closure(): bool                                               $throws
             */
            public function __construct(private readonly \ArrayObject $logs, private readonly \Closure $throws)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (($this->throws)()) {
                    throw new \RuntimeException('logger down');
                }
                $this->logs->append([\is_string($level) ? $level : '?', (string) $message, array_filter($context, is_string(...), \ARRAY_FILTER_USE_KEY)]);
            }
        };

        return new ExecutionRecorder($this->connection, $this->breaker, true, 1, $logger, new LogThrottle(60, 64, fn (): int => $this->now));
    }

    private function record(): ExecutionRecord
    {
        return new ExecutionRecord(Uuid::v7(), Uuid::fromString('01938c4e-0000-7000-8000-000000000001'), 1, 'App\\Message', ExecutionMode::Async, Outcome::Handled, new \DateTimeImmutable('2026-12-01 10:00:00.123', new \DateTimeZone('UTC')), label: 'SECRET-label', payload: ['secret' => 'SECRET-payload']);
    }

    private function logContext(int $index, string $key): mixed
    {
        $entry = $this->logs->getArrayCopy()[$index] ?? self::fail('no log entry '.$index);

        return $entry[2][$key] ?? null;
    }

    private function lastContext(string $key): mixed
    {
        $last = $this->logs[\count($this->logs) - 1] ?? null;

        return null === $last ? null : ($last[2][$key] ?? null);
    }

    /**
     * Final mutation run (B20b): after the cooldown exactly one probe is admitted; further attempts are skipped until
     * the probe ends (success, failure or abandon). The recorder decides every probe in the same call, so this is
     * checked on the breaker itself.
     */
    public function testHalfOpenAdmitsExactlyOneProbe(): void
    {
        $now = 0;
        $breaker = new CircuitBreaker(true, 1, 30, static function () use (&$now): int {
            return $now;
        });
        $breaker->failure();
        self::assertSame(CircuitBreaker::OPEN, $breaker->state());
        $now = 31 * 1_000_000_000;
        self::assertTrue($breaker->allowsAttempt(), 'the probe');
        self::assertSame(CircuitBreaker::HALF_OPEN, $breaker->state());
        self::assertFalse($breaker->allowsAttempt(), 'no second attempt while the probe is open');
        $breaker->abandon();
        self::assertTrue($breaker->allowsAttempt(), 'after an abandoned probe the next one is admitted');
    }
}
