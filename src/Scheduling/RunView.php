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
 * One observed scheduler run: derived status, number of lines (message and target) and executions. Always observed
 * with unknown completeness; $atScanEdge marks a run that may be cut by the bounded scan.
 */
final readonly class RunView
{
    public bool $observed;
    public string $completeness;

    /**
     * @param array<string, int> $lineStates line state => lines
     */
    public function __construct(
        public string $runId,
        public string $schedule,
        public string $taskId,
        public bool $manual,
        public ?\DateTimeImmutable $triggeredAt,
        public string $status,
        public int $lines,
        public int $executions,
        public array $lineStates,
        public bool $atScanEdge,
    ) {
        $this->observed = true;
        $this->completeness = 'unknown';
    }
}
