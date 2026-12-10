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
 * Counters of one prune run: only confirmed (dry run: matching) rows, the soft time budget and the first error that
 * stopped the run.
 *
 * @internal
 */
final class PruneProgress
{
    /** @var array<string, int> */
    public array $executions = [];
    public int $audit = 0;
    public int $batches = 0;
    public int $protectedExecutions = 0;
    public bool $budgetReached = false;
    public ?ActionStatus $errorStatus = null;
    public ?string $error = null;
    public ?string $errorClass = null;
    private readonly int $deadline;

    public function __construct(private readonly int $start, int $budgetSeconds)
    {
        $this->deadline = $start + $budgetSeconds * 1_000_000_000;
    }

    /**
     * Checked before every further batch: a running batch is always completed.
     */
    public function budgetExhausted(): bool
    {
        if (hrtime(true) >= $this->deadline) {
            $this->budgetReached = true;
        }

        return $this->budgetReached;
    }

    public function count(?string $outcome, int $rows): void
    {
        if (null === $outcome) {
            $this->audit += $rows;
        } else {
            $this->executions[$outcome] = ($this->executions[$outcome] ?? 0) + $rows;
        }
        ++$this->batches;
    }

    public function stop(ActionStatus $status, string $reason, ?\Throwable $error = null): void
    {
        $this->errorStatus = $status;
        $this->error = $reason;
        $this->errorClass = null === $error ? null : $error::class;
    }

    public function deleted(): int
    {
        return array_sum($this->executions) + $this->audit;
    }

    public function durationMs(): int
    {
        return intdiv(hrtime(true) - $this->start, 1_000_000);
    }
}
