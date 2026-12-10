<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;

/**
 * One DBAL insert per observed execution on the independent journal connection:
 *  - deadlock / lock wait timeout ("not written") and a connection lost during the insert (ambiguous, also the client
 *    errors that DBAL does not map to ConnectionLost) are repeated at most once with the
 *    same execution id; a unique conflict is only success when the existing row is the own execution (verified);
 *  - the connection is established separately before the insert (also before the repetition): a failed connect
 *    executed no insert, is never ambiguous and is not repeated, even when DBAL maps it to ConnectionLost;
 *  - other errors are dropped and counted; nothing is propagated into the business processing;
 *  - circuit breaker: every admitted attempt ends with exactly one breaker decision: success (the journal
 *    answered, also with a rejected value), failure (infrastructure: connect, reconnect, driver, exhausted
 *    repetition, unverifiable conflict) or abandon (no journal operation: journal connection in a transaction, local
 *    row or value conversion error, error not attributable to the journal);
 *  - never on a connection with an active transaction (no coupling to business transactions);
 *  - diagnostics: counters for every drop; log entries only with technical ids, class and error category;
 *    identical drop reasons throttled (LogThrottle), breaker-open drops never logged per record but aggregated into
 *    the breaker transition entries (opened, probe failed, recovered); logger failures are isolated.
 *
 * @internal
 */
final class ExecutionRecorder
{
    public const string TABLE = 'messenger_execution';
    private const string MESSAGE = 'Messenger Insight journal record not persisted.';

    public int $journalErrors = 0;
    public int $journalDropped = 0;
    public int $breakerOpenDrops = 0;
    public int $duplicates = 0;
    public int $conflicts = 0;
    public int $inserted = 0;
    public int $logEntries = 0;
    private int $openDropsSinceLog = 0;
    private readonly LogThrottle $throttle;

    public function __construct(
        private readonly Connection $connection,
        private readonly CircuitBreaker $breaker = new CircuitBreaker(),
        private readonly bool $retryEnabled = true,
        private readonly int $maxRetries = 1,
        private readonly ?LoggerInterface $logger = null,
        ?LogThrottle $throttle = null,
    ) {
        $this->throttle = $throttle ?? new LogThrottle();
    }

    public function record(ExecutionRecord $record): RecordResult
    {
        $before = $this->breaker->state();
        $probesAbandoned = $this->breaker->probesAbandoned;
        if (!$this->breaker->allowsAttempt()) {
            ++$this->journalDropped;
            ++$this->breakerOpenDrops;
            ++$this->openDropsSinceLog;

            return RecordResult::BreakerOpen;
        }
        $lastError = null;
        try {
            return $this->attempt($record, $lastError);
        } catch (\Throwable $e) {
            $lastError = $e;

            return $this->drop($record, 'unexpected_error', $e, true);
        } finally {
            $this->breaker->abandon(); // a probe without journal decision never stays half-open
            $this->transition($before, $probesAbandoned, $lastError);
        }
    }

    public function breaker(): CircuitBreaker
    {
        return $this->breaker;
    }

    private function attempt(ExecutionRecord $record, ?\Throwable &$lastError): RecordResult
    {
        if ($this->connection->isTransactionActive()) {
            return $this->drop($record, 'journal_connection_in_transaction', null, false);
        }
        try {
            [$row, $types] = self::row($record);
        } catch (\Throwable $e) {
            return $this->drop($record, 'row_build_failed', $e, false);
        }
        $repetitions = 0;
        $ambiguous = false;
        while (true) {
            $failed = $this->connect($record, $ambiguous || $repetitions > 0 ? 'reconnect_failed' : 'connect_failed', $lastError);
            if (null !== $failed) {
                return $failed;
            }
            try {
                $this->connection->insert(self::TABLE, $row, $types);
                $this->breaker->success();
                ++$this->inserted;

                return $ambiguous ? RecordResult::Verified : RecordResult::Inserted;
            } catch (UniqueConstraintViolationException $e) {
                $own = $this->isOwnRow($record);
                if (null === $own) {
                    // the verification got no answer: no evidence of an available journal
                    $lastError = $e;
                    $this->breaker->failure();
                    ++$this->conflicts;

                    return $this->drop($record, 'unique_conflict_unverified', $e, true);
                }
                $this->breaker->success(); // the server answered the insert and the verification
                if ($own) {
                    if ($ambiguous) {
                        return RecordResult::Verified;
                    }
                    ++$this->duplicates;

                    return RecordResult::Duplicate;
                }
                ++$this->conflicts;

                return $this->drop($record, 'foreign_execution_id_conflict', $e, false);
            } catch (ConversionException $e) {
                return $this->drop($record, 'value_conversion_failed', $e, true); // local data error, nothing sent
            } catch (DriverException $e) {
                $lost = ConnectionErrors::lostDuringStatement($e); // also the client errors DBAL does not map to ConnectionLost
                if ($lost || $e instanceof RetryableException) {
                    ++$this->journalErrors;
                    $lastError = $e;
                    if ($lost) {
                        ConnectionErrors::discard($this->connection); // also without a repetition: no dead handle for the next execution
                    }
                    if (!$this->retryEnabled || $repetitions >= $this->maxRetries) {
                        $this->breaker->failure();

                        return $this->drop($record, 'retry_exhausted', $e, false);
                    }
                    ++$repetitions;
                    if ($lost) {
                        $ambiguous = true; // outcome unknown: the repetition and the verification decide
                    }
                    continue;
                }
                $lastError = $e;
                if (self::isDataRejection($e)) {
                    $this->breaker->success(); // the server answered and rejected the values: available journal

                    return $this->drop($record, 'value_rejected', $e, true);
                }
                $this->breaker->failure();

                return $this->drop($record, 'driver_error', $e, true);
            }
        }
    }

    /**
     * Separate connect before the insert and before a repetition: returns null when connected.
     */
    private function connect(ExecutionRecord $record, string $reason, ?\Throwable &$lastError): ?RecordResult
    {
        if ($this->connection->isConnected()) {
            return null;
        }
        try {
            $this->connection->getNativeConnection();

            return null;
        } catch (\Throwable $e) {
            $lastError = $e;
            $this->breaker->failure();

            return $this->drop($record, $reason, $e, true);
        }
    }

    /**
     * SQLSTATE class 22 (data exception) and 23 (integrity constraint; the unique case is handled before): the server
     * answered and rejected the values, which is no evidence of an unavailable journal.
     */
    private static function isDataRejection(DriverException $e): bool
    {
        $state = $e->getSQLState();

        return null !== $state && (str_starts_with($state, '22') || str_starts_with($state, '23'));
    }

    /**
     * True: the row with this execution id is the own execution; false: a foreign row; null: not verifiable.
     */
    private function isOwnRow(ExecutionRecord $record): ?bool
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT trace_id, attempt, message_class, outcome FROM '.self::TABLE.' WHERE execution_id = ?',
                [$record->executionId],
                ['uuid'],
            );
        } catch (\Throwable) {
            return null;
        }
        if (false === $row) {
            return false;
        }
        try {
            $trace = $this->connection->convertToPHPValue($row['trace_id'], 'uuid');
        } catch (\Throwable) {
            return false;
        }
        $attempt = is_numeric($row['attempt']) ? (int) $row['attempt'] : null;

        return $trace instanceof Uuid && $trace->equals($record->traceId) && $attempt === $record->attempt
            && $row['message_class'] === $record->messageClass && $row['outcome'] === $record->outcome->value;
    }

    private function drop(ExecutionRecord $record, string $category, ?\Throwable $e, bool $countError): RecordResult
    {
        if ($countError) {
            ++$this->journalErrors;
        }
        ++$this->journalDropped;
        $suppressed = $this->throttle->admit($category.'|'.(null === $e ? '' : $e::class.'|'.$e->getCode()));
        if (null !== $suppressed) {
            $this->log('warning', self::MESSAGE, [
                'execution_id' => $record->executionId->toRfc4122(),
                'message_class' => $record->messageClass,
                'attempt' => $record->attempt,
                'outcome' => $record->outcome->value,
                'reason' => $category,
                'error_category' => null === $e ? null : $e::class,
                'error_code' => null === $e ? null : $e->getCode(),
                'suppressed_since_last_entry' => $suppressed,
            ]);
        }

        return RecordResult::Dropped;
    }

    /**
     * Breaker transitions of this record() call: bounded by the cooldown, never per dropped record.
     */
    private function transition(string $before, int $probesAbandoned, ?\Throwable $lastError): void
    {
        $after = $this->breaker->state();
        $context = [
            'breaker_state' => $after,
            'consecutive_failures' => $this->breaker->consecutiveFailures(),
            'dropped_while_open' => $this->openDropsSinceLog,
            'journal_dropped_total' => $this->journalDropped,
            'error_category' => null === $lastError ? null : $lastError::class,
        ];
        if (CircuitBreaker::CLOSED === $before && CircuitBreaker::OPEN === $after) {
            $this->log('error', 'Messenger Insight journal circuit breaker opened: journal records are dropped during the cooldown.', $context);
        } elseif (CircuitBreaker::OPEN === $before && CircuitBreaker::CLOSED === $after) {
            $this->log('warning', 'Messenger Insight journal circuit breaker closed: journal recovered.', $context);
            $this->openDropsSinceLog = 0;
        } elseif (CircuitBreaker::OPEN === $before && CircuitBreaker::OPEN === $after && $this->breaker->probesAbandoned === $probesAbandoned) {
            $this->log('error', 'Messenger Insight journal circuit breaker probe failed: breaker stays open.', $context);
            $this->openDropsSinceLog = 0;
        } elseif ($this->breaker->probesAbandoned !== $probesAbandoned && null !== $this->throttle->admit('probe_abandoned')) {
            $this->log('info', 'Messenger Insight journal circuit breaker probe not performed (no journal operation).', $context);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->log($level, $message, $context);
            ++$this->logEntries;
        } catch (\Throwable) {
            // a failing logger never changes the journal result or the business outcome
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string|ParameterType>}
     */
    public static function row(ExecutionRecord $r): array
    {
        $row = [
            'execution_id' => $r->executionId,
            'trace_id' => $r->traceId,
            'attempt' => $r->attempt,
            'message_id' => $r->messageId,
            'correlation_id' => $r->correlationId,
            'causation_id' => $r->causationId,
            'message_class' => $r->messageClass,
            'label' => $r->label,
            'tags' => $r->tags,
            'tag_path' => $r->tagPath,
            'bus' => $r->bus,
            'transport' => $r->transport,
            'execution_mode' => $r->executionMode->value,
            'outcome' => $r->outcome->value,
            'skip_reason' => $r->skipReason,
            'dispatched_at' => $r->dispatchedAt,
            'queued_at' => $r->queuedAt,
            'available_at' => $r->availableAt,
            'received_at' => $r->receivedAt,
            'started_at' => $r->startedAt,
            'finished_at' => $r->finishedAt,
            'wait_ms' => $r->waitMs,
            'queue_latency_ms' => $r->queueLatencyMs,
            'run_ms' => $r->runMs,
            'memory_peak' => $r->memoryPeak,
            'worker_id' => $r->workerId,
            'worker' => $r->worker,
            'error_class' => $r->errorClass,
            'error_message' => $r->errorMessage,
            'error_details' => $r->errorDetails,
            'handlers' => $r->handlers,
            'payload' => $r->payload,
            'redelivery_count' => $r->redeliveryCount,
            'application_version' => $r->applicationVersion,
            'schedule_run_id' => $r->scheduleRunId,
            'schedule_name' => $r->scheduleName,
            'schedule_task_id' => $r->scheduleTaskId,
            'schedule_triggered_at' => $r->scheduleTriggeredAt,
            'schedule_manual' => $r->scheduleManual,
        ];
        $types = [
            'execution_id' => 'uuid',
            'trace_id' => 'uuid',
            'worker_id' => 'uuid',
            'schedule_run_id' => 'uuid',
            'attempt' => ParameterType::INTEGER,
            'tags' => Types::JSON,
            'error_details' => Types::JSON,
            'handlers' => Types::JSON,
            'payload' => Types::JSON,
            'dispatched_at' => UtcDateTimeMsType::NAME,
            'queued_at' => UtcDateTimeMsType::NAME,
            'available_at' => UtcDateTimeMsType::NAME,
            'received_at' => UtcDateTimeMsType::NAME,
            'started_at' => UtcDateTimeMsType::NAME,
            'finished_at' => UtcDateTimeMsType::NAME,
            'schedule_triggered_at' => UtcDateTimeMsType::NAME,
            'wait_ms' => Types::BIGINT,
            'queue_latency_ms' => Types::BIGINT,
            'run_ms' => Types::BIGINT,
            'memory_peak' => Types::BIGINT,
            'redelivery_count' => ParameterType::INTEGER,
            'schedule_manual' => Types::BOOLEAN,
        ];

        return [$row, $types];
    }
}
