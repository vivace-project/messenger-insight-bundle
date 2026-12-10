<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

use Vivace\MessengerInsightBundle\Action\ActionStatus;

/**
 * Result of one prune run: only confirmed deletions are counted. $complete is false when the soft time budget ended the
 * run (a successful, incomplete run: the next run continues with the remaining data) or when an error or a lost lock
 * stopped it. A dry run counts the executions and audit entries the rules would delete now; a later run may delete a
 * different set. $auditStatus is null for a dry run and for refusals before the audit entry, "pending" when the
 * final audit update failed.
 */
final readonly class PruneResult
{
    /**
     * @param array<string, int>                           $executions  deleted (dry run: matching) executions per outcome
     * @param list<array{schedule: string, task: ?string}> $orphanTasks tasks classified as orphaned in this run
     * @param array<string, mixed>                         $details     bounded, without execution data
     */
    public function __construct(
        public ActionStatus $status,
        public string $reason,
        public bool $dryRun,
        public bool $complete,
        public array $executions = [],
        public int $audit = 0,
        public int $batches = 0,
        public int $protectedRuns = 0,
        public int $protectedExecutions = 0,
        public array $orphanTasks = [],
        public int $durationMs = 0,
        public ?string $actionId = null,
        public ?string $auditStatus = null,
        public array $details = [],
    ) {
    }

    public function executionsTotal(): int
    {
        return array_sum($this->executions);
    }

    /**
     * A successful run, also when the time budget ended it.
     */
    public function isSuccessful(): bool
    {
        return ActionStatus::Success === $this->status;
    }

    public function withAudit(string $actionId, string $auditStatus): self
    {
        return new self($this->status, $this->reason, $this->dryRun, $this->complete, $this->executions, $this->audit, $this->batches, $this->protectedRuns, $this->protectedExecutions, $this->orphanTasks, $this->durationMs, $actionId, $auditStatus, $this->details);
    }
}
