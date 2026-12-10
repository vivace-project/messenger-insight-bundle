<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Metadata\Tags;

/**
 * Journal rows written through the product's recorder (the real encoding of every column), for the read and
 * statistics tests.
 */
trait JournalRows
{
    /**
     * @param list<string>               $tags
     * @param array<string, mixed>|null  $payload
     * @param list<array<string, mixed>> $handlers
     */
    private function record(
        \DateTimeImmutable $finishedAt,
        Outcome $outcome = Outcome::Handled,
        string $messageClass = 'App\\Message\\Ping',
        ?string $label = null,
        array $tags = [],
        string $worker = 'host:1',
        string $transport = 'async',
        ?string $errorClass = null,
        ?string $errorMessage = null,
        ?int $attempt = 1,
        ?int $runMs = null,
        ?Uuid $trace = null,
        ?array $payload = null,
        array $handlers = [],
        ?int $waitMs = null,
        ?int $queueLatencyMs = null,
        ?int $memoryPeak = null,
        ?string $version = null,
        ?string $skipReason = null,
        ?Uuid $run = null,
        ?Uuid $workerId = null,
        ?string $schedule = null,
        ?string $task = null,
        ?\DateTimeImmutable $triggeredAt = null,
        bool $manual = false,
        ?ExecutionMode $mode = null,
    ): string {
        $recorder = $this->service('mi_test.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        $id = Uuid::v7();
        $result = $recorder->record(new ExecutionRecord(
            executionId: $id,
            traceId: $trace ?? Uuid::v7(),
            attempt: $attempt,
            messageClass: $messageClass,
            executionMode: $mode ?? ('' === $transport ? ExecutionMode::Sync : ExecutionMode::Async),
            outcome: $outcome,
            finishedAt: $finishedAt,
            label: $label,
            tags: $tags,
            tagPath: Tags::path($tags),
            transport: '' === $transport ? null : $transport, // synchronous: no transport, as the product writes it
            runMs: $runMs,
            worker: $worker,
            workerId: $workerId,
            errorClass: $errorClass,
            errorMessage: $errorMessage,
            handlers: $handlers,
            payload: $payload,
            waitMs: $waitMs,
            queueLatencyMs: $queueLatencyMs,
            memoryPeak: $memoryPeak,
            applicationVersion: $version,
            skipReason: $skipReason,
            scheduleRunId: $run,
            scheduleName: $schedule,
            scheduleTaskId: $task,
            scheduleTriggeredAt: $triggeredAt,
            scheduleManual: $manual,
        ));
        self::assertSame('Inserted', $result->name, 'test row written');

        return $id->toRfc4122();
    }
}
