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
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Journal\RecordResult;
use Vivace\MessengerInsightBundle\Tests\Support\DbalTypes;
use Vivace\MessengerInsightBundle\Tests\Support\FaultyConnection;

/**
 * Recorder and circuit breaker. The DBAL faults are simulated with a wrapper connection; real server faults are part of
 * the server
 * suite.
 *
 * Proves [test-plan/TM-07, TM-09]
 */
final class RecorderAndBreakerTest extends TestCase
{
    public const string TABLE_SQL = 'CREATE TABLE messenger_execution (id INTEGER PRIMARY KEY AUTOINCREMENT, execution_id BLOB NOT NULL UNIQUE, trace_id BLOB NOT NULL, attempt INTEGER, message_id VARCHAR(64), correlation_id VARCHAR(64), causation_id VARCHAR(64), message_class VARCHAR(255) NOT NULL, label CLOB, tags CLOB NOT NULL, tag_path CLOB NOT NULL, bus VARCHAR(64), transport VARCHAR(64), execution_mode VARCHAR(16) NOT NULL, outcome VARCHAR(16) NOT NULL, skip_reason VARCHAR(32), dispatched_at DATETIME, queued_at DATETIME, available_at DATETIME, received_at DATETIME, started_at DATETIME, finished_at DATETIME NOT NULL, wait_ms BIGINT, queue_latency_ms BIGINT, run_ms BIGINT, memory_peak BIGINT, worker_id BLOB, worker VARCHAR(128), error_class VARCHAR(255), error_message CLOB, error_details CLOB, handlers CLOB NOT NULL, payload CLOB, redelivery_count INTEGER, application_version VARCHAR(128), schedule_run_id BLOB, schedule_name VARCHAR(128), schedule_task_id VARCHAR(255), schedule_triggered_at DATETIME, schedule_manual BOOLEAN NOT NULL)';
    private Connection $connection;
    private string $file;
    /** @var \ArrayObject<int, array{string, array<string, mixed>}>|null */
    private ?\ArrayObject $logStore = null;

    protected function setUp(): void
    {
        FaultyConnection::reset();
        $this->file = sys_get_temp_dir().'/mi-recorder-'.bin2hex(random_bytes(4)).'.db';
        // a file database: closing the connection after a lost connection must not lose the database
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file, 'wrapperClass' => FaultyConnection::class], DbalTypes::configuration());
        $this->connection->executeStatement(self::TABLE_SQL);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        @unlink($this->file);
    }

    public function testInsertOnceAndDuplicateIsNoSecondRow(): void
    {
        $recorder = $this->recorder();
        $record = $this->record();
        self::assertSame(RecordResult::Inserted, $recorder->record($record));
        self::assertSame(RecordResult::Duplicate, $recorder->record($record), 'same execution twice: no second row, no event');
        self::assertSame(1, $this->rowCount());
    }

    public function testForeignExecutionIdConflictIsNotOwnSuccess(): void
    {
        $recorder = $this->recorder();
        $record = $this->record();
        $recorder->record($record);
        $foreign = $this->record(executionId: $record->executionId, traceId: Uuid::v7());
        self::assertSame(RecordResult::Dropped, $recorder->record($foreign));
        self::assertSame(1, $recorder->conflicts);
        self::assertSame(1, $recorder->journalDropped);
    }

    /**
     * Final mutation run (B19b): an own row must match trace, attempt, message class and outcome, not the trace alone.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function foreignRowsWithTheSameTrace(): iterable
    {
        yield 'other attempt' => [['attempt' => 2]];
        yield 'other message class' => [['messageClass' => 'App\\Other']];
        yield 'other outcome' => [['outcome' => Outcome::Failed]];
    }

    /**
     * @param array<string, mixed> $difference
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignRowsWithTheSameTrace')]
    public function testConflictWithTheSameTraceButOtherValuesIsForeign(array $difference): void
    {
        $recorder = $this->recorder();
        $record = $this->record();
        self::assertSame(RecordResult::Inserted, $recorder->record($record));
        $attempt = $difference['attempt'] ?? $record->attempt;
        $class = $difference['messageClass'] ?? $record->messageClass;
        $outcome = $difference['outcome'] ?? $record->outcome;
        \assert((null === $attempt || \is_int($attempt)) && \is_string($class) && $outcome instanceof Outcome);
        $other = new ExecutionRecord($record->executionId, $record->traceId, $attempt, $class, $record->executionMode, $outcome, $record->finishedAt);
        self::assertSame(RecordResult::Dropped, $recorder->record($other));
        self::assertSame(1, $recorder->conflicts);
    }

    public function testDeadlockIsRepeatedOnceWithTheSameId(): void
    {
        FaultyConnection::$plan = ['deadlock'];
        $recorder = $this->recorder();
        self::assertSame(RecordResult::Inserted, $recorder->record($this->record()));
        self::assertSame(2, FaultyConnection::$journalInserts);
        self::assertSame(1, $recorder->journalErrors);
    }

    public function testAmbiguousConnectionLossIsVerifiedOverTheUniqueConstraint(): void
    {
        FaultyConnection::$plan = ['lost_after']; // the server wrote the row, the answer was lost
        $recorder = $this->recorder();
        self::assertSame(RecordResult::Verified, $recorder->record($this->record()), 'repetition meets the own row: persisted');
        self::assertSame(1, $this->rowCount());
        FaultyConnection::$plan = ['lost_after_client_error']; // the same as MySQL client error 2013, not mapped to ConnectionLost by DBAL
        self::assertSame(RecordResult::Verified, $recorder->record($this->record()), 'also ambiguous: repeated and verified');
        self::assertSame(2, $this->rowCount());
    }

    public function testALostConnectionWithoutRepetitionLeavesNoDeadHandleForTheNextExecution(): void
    {
        $recorder = $this->recorder(retry: false);
        FaultyConnection::$plan = ['lost_after_client_error'];
        self::assertSame(RecordResult::Dropped, $recorder->record($this->record()), 'not repeated: dropped as retry_exhausted');
        self::assertSame(RecordResult::Inserted, $recorder->record($this->record()), 'the next execution reconnects instead of meeting the dead handle');
    }

    public function testRetryIsBoundedAndDisableable(): void
    {
        FaultyConnection::$plan = ['lost_before', 'lost_before'];
        self::assertSame(RecordResult::Dropped, $this->recorder()->record($this->record()));
        self::assertSame(2, FaultyConnection::$journalInserts, 'at most one additional insert');
        FaultyConnection::$plan = ['deadlock'];
        FaultyConnection::$journalInserts = 0;
        self::assertSame(RecordResult::Dropped, $this->recorder(retry: false)->record($this->record()));
        self::assertSame(1, FaultyConnection::$journalInserts);
    }

    public function testJournalConnectionInATransactionIsNeverUsed(): void
    {
        $this->connection->beginTransaction();
        $recorder = $this->recorder();
        self::assertSame(RecordResult::Dropped, $recorder->record($this->record()));
        $this->connection->rollBack();
        self::assertSame(0, $this->rowCount());
        self::assertSame('journal_connection_in_transaction', $this->logs()[0][1]['reason'] ?? null);
    }

    public function testFallbackLogContainsNoSensitiveData(): void
    {
        FaultyConnection::$plan = ['driver_error'];
        $record = $this->record(label: 'SECRET-label', payload: ['secret' => 'SECRET-payload']);
        $this->recorder()->record($record);
        $logged = json_encode($this->logs(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SECRET', $logged);
        self::assertStringContainsString($record->executionId->toRfc4122(), $logged);
    }

    public function testBreakerOpensSkipsAndRecoversWithOneProbe(): void
    {
        $now = 0;
        $breaker = new CircuitBreaker(true, 3, 30, static function () use (&$now): int {
            return $now;
        });
        $recorder = $this->recorder(breaker: $breaker);
        FaultyConnection::$plan = ['driver_error', 'driver_error', 'driver_error'];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(RecordResult::Dropped, $recorder->record($this->record()));
        }
        self::assertSame(CircuitBreaker::OPEN, $breaker->state());
        $inserts = FaultyConnection::$journalInserts;
        self::assertSame(RecordResult::BreakerOpen, $recorder->record($this->record()));
        self::assertSame($inserts, FaultyConnection::$journalInserts, 'no connection attempt during the cooldown');
        $now += 30 * 1_000_000_000;
        FaultyConnection::$plan = ['driver_error'];
        self::assertSame(RecordResult::Dropped, $recorder->record($this->record()), 'half-open probe fails');
        self::assertSame(CircuitBreaker::OPEN, $breaker->state());
        self::assertSame(RecordResult::BreakerOpen, $recorder->record($this->record()));
        $now += 30 * 1_000_000_000;
        self::assertSame(RecordResult::Inserted, $recorder->record($this->record()), 'successful probe closes');
        self::assertSame(CircuitBreaker::CLOSED, $breaker->state());
        self::assertSame(2, $breaker->opened);
        self::assertGreaterThanOrEqual(2, $breaker->skipped);
    }

    public function testDisabledBreakerNeverOpens(): void
    {
        $breaker = new CircuitBreaker(false, 1, 30);
        $breaker->failure();
        $breaker->failure();
        self::assertTrue($breaker->allowsAttempt());
        self::assertSame(CircuitBreaker::CLOSED, $breaker->state());
    }

    public function testBigintDurationsAboveTheFormerIntRange(): void
    {
        $record = $this->record(runMs: 3_000_000_000, waitMs: 2_147_483_648);
        $this->recorder()->record($record);
        $row = $this->connection->fetchAssociative('SELECT run_ms, wait_ms FROM messenger_execution');
        self::assertIsArray($row);
        self::assertSame('3000000000', (string) (\is_scalar($row['run_ms']) ? $row['run_ms'] : ''), 'no capping at the INT limit');
        self::assertSame('2147483648', (string) (\is_scalar($row['wait_ms']) ? $row['wait_ms'] : ''));
    }

    private function recorder(bool $retry = true, ?CircuitBreaker $breaker = null): ExecutionRecorder
    {
        $collected = new \ArrayObject();
        $this->logStore = $collected;
        $logger = new class($collected) extends AbstractLogger {
            /** @param \ArrayObject<int, array{string, array<string, mixed>}> $logs */
            public function __construct(private readonly \ArrayObject $logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs->append([(string) $message, array_filter($context, is_string(...), \ARRAY_FILTER_USE_KEY)]);
            }
        };

        return new ExecutionRecorder($this->connection, $breaker ?? new CircuitBreaker(), $retry, 1, $logger);
    }

    /**
     * @param array<mixed>|null $payload
     */
    private function record(?Uuid $executionId = null, ?Uuid $traceId = null, ?string $label = null, ?array $payload = null, ?int $runMs = 5, ?int $waitMs = null): ExecutionRecord
    {
        return new ExecutionRecord(
            executionId: $executionId ?? Uuid::v7(),
            traceId: $traceId ?? Uuid::fromString('01938c4e-0000-7000-8000-000000000001'),
            attempt: 1,
            messageClass: 'App\\Message',
            executionMode: ExecutionMode::Async,
            outcome: Outcome::Handled,
            finishedAt: new \DateTimeImmutable('2026-12-01 10:00:00.123', new \DateTimeZone('UTC')),
            label: $label,
            waitMs: $waitMs,
            runMs: $runMs,
            payload: $payload,
        );
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private function logs(): array
    {
        return null === $this->logStore ? [] : array_values($this->logStore->getArrayCopy());
    }

    private function rowCount(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_execution');

        return is_numeric($count) ? (int) $count : self::fail('no count');
    }
}
