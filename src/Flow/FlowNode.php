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
 * One logical message of an observed flow: the executions of the same native message id (or,
 * without message id, of the same trace) grouped; a placeholder stands for a referenced parent that was not observed.
 * Read-only projection without payload, stack traces, error details or handler results.
 */
final class FlowNode
{
    /** @var list<FlowNode> */
    public array $children = [];
    /** The node was reached again through a causation cycle; its children are not expanded a second time. */
    public bool $cycle = false;
    /** Children exist but were not expanded (depth or node limit). */
    public bool $childrenTruncated = false;

    /**
     * @param list<string> $traceIds
     * @param list<string> $transports
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $messageId,
        public readonly ?string $messageClass,
        public readonly ?string $label,
        public readonly string $outcome,
        public readonly bool $retried,
        public readonly int $executions,
        public readonly ?int $attempts,
        public readonly array $transports,
        public readonly array $traceIds,
        public readonly ?string $lastExecutionId,
        public readonly bool $placeholder,
        public readonly bool $current,
        public readonly bool $ambiguousParent = false,
    ) {
    }
}
