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
 * Result of a batch on exactly one transport: one audit entry for the batch, item
 * results, deduplicated ids, and not processed items after an abort (unknown, partial, systemic failure, lost lock,
 * soft time budget). A batch may be partially successful; it is never repeated automatically.
 */
final readonly class BatchResult
{
    /**
     * @param list<BatchItem>    $items        item results in request order (deduplicated)
     * @param list<string>       $deduplicated ids given more than once (processed once)
     * @param array<string, int> $counts       status value => number of items
     */
    public function __construct(
        public ActionStatus $status,
        public string $reason,
        public string $operation,
        public string $transport,
        public ?string $actionId,
        public ?string $auditStatus,
        public int $requested,
        public array $deduplicated,
        public array $items,
        public array $counts,
        public ?string $aborted,
    ) {
    }

    public function auditCompleted(): bool
    {
        return null !== $this->auditStatus && 'pending' !== $this->auditStatus;
    }
}
