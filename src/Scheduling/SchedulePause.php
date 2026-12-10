<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

/**
 * Current pause of a schedule or task scope; managed by the pause management of the scheduler integration.
 * No setters.
 */
class SchedulePause
{
    private int $id;
    private string $scheduleName;
    private ?string $taskId = null;
    private string $scopeKey;
    private \DateTimeImmutable $pausedAt;
    private string $pausedBy;
    private ?string $reason = null;
    private ?\DateTimeImmutable $resumeAt = null;
    private int $skippedCount;
    private ?\DateTimeImmutable $lastSkippedAt = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getScheduleName(): string
    {
        return $this->scheduleName;
    }

    public function getTaskId(): ?string
    {
        return $this->taskId;
    }

    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    public function getPausedAt(): \DateTimeImmutable
    {
        return $this->pausedAt;
    }

    public function getPausedBy(): string
    {
        return $this->pausedBy;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getResumeAt(): ?\DateTimeImmutable
    {
        return $this->resumeAt;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    public function getLastSkippedAt(): ?\DateTimeImmutable
    {
        return $this->lastSkippedAt;
    }
}
