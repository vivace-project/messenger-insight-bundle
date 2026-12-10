<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Event;

use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\Outcome;

/**
 * Dispatched after an execution was persisted in the journal, never before and never when the insert
 * failed. Contains only already redacted and limited data: no payload, no handler results, no error message. Runs in
 * the worker: listeners must be fast. Listener exceptions are caught and logged; they never change the business
 * outcome and never cause a reprocessing. Best effort, no guaranteed delivery for business-critical follow-ups.
 */
final readonly class ExecutionRecordedEvent
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $executionId,
        public string $traceId,
        public ?int $attempt,
        public string $messageClass,
        public Outcome $outcome,
        public ExecutionMode $executionMode,
        public ?string $transport,
        public ?string $bus,
        public ?string $label,
        public array $tags,
        public \DateTimeImmutable $finishedAt,
        public ?int $runMs,
        public ?string $errorClass,
    ) {
    }
}
