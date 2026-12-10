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
 * Journaled execution. Written exactly once by DBAL insert (ExecutionRecorder); this entity is the ORM read model for
 * later detail views. No setters.
 */
class Execution
{
    private int $id;
    private Uuid $executionId;
    private Uuid $traceId;
    private ?int $attempt = null;
    private ?string $messageId = null;
    private ?string $correlationId = null;
    private ?string $causationId = null;
    private string $messageClass;
    private ?string $label = null;
    /** @var array<mixed> */
    private array $tags;
    private string $tagPath;
    private ?string $bus = null;
    private ?string $transport = null;
    private ExecutionMode $executionMode;
    private Outcome $outcome;
    private ?string $skipReason = null;
    private ?\DateTimeImmutable $dispatchedAt = null;
    private ?\DateTimeImmutable $queuedAt = null;
    private ?\DateTimeImmutable $availableAt = null;
    private ?\DateTimeImmutable $receivedAt = null;
    private ?\DateTimeImmutable $startedAt = null;
    private \DateTimeImmutable $finishedAt;
    private ?int $waitMs = null;
    private ?int $queueLatencyMs = null;
    private ?int $runMs = null;
    private ?int $memoryPeak = null;
    private ?Uuid $workerId = null;
    private ?string $worker = null;
    private ?string $errorClass = null;
    private ?string $errorMessage = null;
    /** @var array<mixed>|null */
    private ?array $errorDetails = null;
    /** @var array<mixed> */
    private array $handlers;
    /** @var array<mixed>|null */
    private ?array $payload = null;
    private ?int $redeliveryCount = null;
    private ?string $applicationVersion = null;
    private ?Uuid $scheduleRunId = null;
    private ?string $scheduleName = null;
    private ?string $scheduleTaskId = null;
    private ?\DateTimeImmutable $scheduleTriggeredAt = null;
    private bool $scheduleManual;

    public function getId(): int
    {
        return $this->id;
    }

    public function getExecutionId(): Uuid
    {
        return $this->executionId;
    }

    public function getTraceId(): Uuid
    {
        return $this->traceId;
    }

    public function getAttempt(): ?int
    {
        return $this->attempt;
    }

    public function getMessageId(): ?string
    {
        return $this->messageId;
    }

    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    public function getCausationId(): ?string
    {
        return $this->causationId;
    }

    public function getMessageClass(): string
    {
        return $this->messageClass;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * @return array<mixed>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    public function getTagPath(): string
    {
        return $this->tagPath;
    }

    public function getBus(): ?string
    {
        return $this->bus;
    }

    public function getTransport(): ?string
    {
        return $this->transport;
    }

    public function getExecutionMode(): ExecutionMode
    {
        return $this->executionMode;
    }

    public function getOutcome(): Outcome
    {
        return $this->outcome;
    }

    public function getSkipReason(): ?string
    {
        return $this->skipReason;
    }

    public function getDispatchedAt(): ?\DateTimeImmutable
    {
        return $this->dispatchedAt;
    }

    public function getQueuedAt(): ?\DateTimeImmutable
    {
        return $this->queuedAt;
    }

    public function getAvailableAt(): ?\DateTimeImmutable
    {
        return $this->availableAt;
    }

    public function getReceivedAt(): ?\DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): \DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getWaitMs(): ?int
    {
        return $this->waitMs;
    }

    public function getQueueLatencyMs(): ?int
    {
        return $this->queueLatencyMs;
    }

    public function getRunMs(): ?int
    {
        return $this->runMs;
    }

    public function getMemoryPeak(): ?int
    {
        return $this->memoryPeak;
    }

    public function getWorkerId(): ?Uuid
    {
        return $this->workerId;
    }

    public function getWorker(): ?string
    {
        return $this->worker;
    }

    public function getErrorClass(): ?string
    {
        return $this->errorClass;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * @return array<mixed>|null
     */
    public function getErrorDetails(): ?array
    {
        return $this->errorDetails;
    }

    /**
     * @return array<mixed>
     */
    public function getHandlers(): array
    {
        return $this->handlers;
    }

    /**
     * @return array<mixed>|null
     */
    public function getPayload(): ?array
    {
        return $this->payload;
    }

    public function getRedeliveryCount(): ?int
    {
        return $this->redeliveryCount;
    }

    public function getApplicationVersion(): ?string
    {
        return $this->applicationVersion;
    }

    public function getScheduleRunId(): ?Uuid
    {
        return $this->scheduleRunId;
    }

    public function getScheduleName(): ?string
    {
        return $this->scheduleName;
    }

    public function getScheduleTaskId(): ?string
    {
        return $this->scheduleTaskId;
    }

    public function getScheduleTriggeredAt(): ?\DateTimeImmutable
    {
        return $this->scheduleTriggeredAt;
    }

    public function isScheduleManual(): bool
    {
        return $this->scheduleManual;
    }
}
