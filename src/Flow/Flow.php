<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Flow;

/**
 * Observed flow summary: roots (several allowed), limits reached are reported
 * transparently, never a silent cut. Only an observed summary, no perfect delivery reconstruction.
 */
final readonly class Flow
{
    /**
     * @param list<FlowNode> $roots
     */
    public function __construct(
        public ?string $correlationId,
        public array $roots,
        public int $nodes,
        /** The correlation has more journal rows than the related limit (further results possible). */
        public bool $relatedLimitReached,
        public bool $nodeLimitReached,
        public bool $depthLimitReached,
        public int $cycles,
        public ?string $currentExecutionId,
        /** Why no complete flow was resolved: "no_correlation" (no native correlation id), "not_found". */
        public ?string $incompleteReason = null,
    ) {
    }

    public function isComplete(): bool
    {
        return null === $this->incompleteReason && !$this->relatedLimitReached && !$this->nodeLimitReached && !$this->depthLimitReached;
    }
}
