<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

/**
 * Result of one administrative action: the known mutation outcome and the audit status are
 * separate. $auditStatus is null when the action was refused before the audit entry (nothing changed, no entry),
 * "pending" when the final audit update failed (the mutation is never repeated). $duplicatePossible marks that a copy
 * may exist next to the original (lock lost during the send, original not removed after a send).
 */
final readonly class ActionResult
{
    /**
     * @param array<string, mixed> $details bounded, without payloads or message objects
     */
    public function __construct(
        public ActionStatus $status,
        public string $reason,
        public ?string $actionId = null,
        public ?string $auditStatus = null,
        public bool $duplicatePossible = false,
        public array $details = [],
    ) {
    }

    public function auditCompleted(): bool
    {
        return null !== $this->auditStatus && 'pending' !== $this->auditStatus;
    }

    public function withAudit(string $actionId, string $auditStatus): self
    {
        return new self($this->status, $this->reason, $actionId, $auditStatus, $this->duplicatePossible, $this->details);
    }

    /**
     * @param array<string, mixed> $details
     */
    public function withDetails(array $details): self
    {
        return new self($this->status, $this->reason, $this->actionId, $this->auditStatus, $this->duplicatePossible, $details + $this->details);
    }
}
