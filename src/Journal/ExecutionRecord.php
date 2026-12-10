<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

use Symfony\Component\Uid\Uuid;

/**
 * Complete, already redacted and limited journal row of one execution, written exactly once.
 *
 * @internal
 */
final readonly class ExecutionRecord
{
    /**
     * @param list<string>               $tags
     * @param array<mixed>|null          $errorDetails
     * @param list<array<string, mixed>> $handlers
     * @param array<mixed>|null          $payload
     */
    public function __construct(
        public Uuid $executionId,
        public Uuid $traceId,
        public ?int $attempt,
        public string $messageClass,
        public ExecutionMode $executionMode,
        public Outcome $outcome,
        public \DateTimeImmutable $finishedAt,
        public ?string $messageId = null,
        public ?string $correlationId = null,
        public ?string $causationId = null,
        public ?string $label = null,
        public array $tags = [],
        public string $tagPath = '',
        public ?string $bus = null,
        public ?string $transport = null,
        public ?string $skipReason = null,
        public ?\DateTimeImmutable $dispatchedAt = null,
        public ?\DateTimeImmutable $queuedAt = null,
        public ?\DateTimeImmutable $availableAt = null,
        public ?\DateTimeImmutable $receivedAt = null,
        public ?\DateTimeImmutable $startedAt = null,
        public ?int $waitMs = null,
        public ?int $queueLatencyMs = null,
        public ?int $runMs = null,
        public ?int $memoryPeak = null,
        public ?Uuid $workerId = null,
        public ?string $worker = null,
        public ?string $errorClass = null,
        public ?string $errorMessage = null,
        public ?array $errorDetails = null,
        public array $handlers = [],
        public ?array $payload = null,
        public ?int $redeliveryCount = null,
        public ?string $applicationVersion = null,
        public ?Uuid $scheduleRunId = null,
        public ?string $scheduleName = null,
        public ?string $scheduleTaskId = null,
        public ?\DateTimeImmutable $scheduleTriggeredAt = null,
        public bool $scheduleManual = false,
    ) {
    }
}
