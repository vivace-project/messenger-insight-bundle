<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Audit;

use Symfony\Component\Uid\Uuid;

/**
 * Audit entry of an auditable administrative action, written audit-first by the action infrastructure. No setters.
 */
class AuditEntry
{
    private int $id;
    private Uuid $actionId;
    private string $action;
    private string $actorIdentifier;
    private string $source;
    private string $targetType;
    private ?string $targetIdentifier = null;
    private ?Uuid $traceId = null;
    private string $status;
    private \DateTimeImmutable $createdAt;
    private ?\DateTimeImmutable $finishedAt = null;
    /** @var array<mixed> */
    private array $details;

    public function getId(): int
    {
        return $this->id;
    }

    public function getActionId(): Uuid
    {
        return $this->actionId;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getActorIdentifier(): string
    {
        return $this->actorIdentifier;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getTargetType(): string
    {
        return $this->targetType;
    }

    public function getTargetIdentifier(): ?string
    {
        return $this->targetIdentifier;
    }

    public function getTraceId(): ?Uuid
    {
        return $this->traceId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * @return array<mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
