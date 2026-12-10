<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;

/**
 * One worker delivery [tech-decisions/TD-036]: created by the receiving process at WorkerMessageReceivedEvent and
 * carried by the
 * NonSendable DeliveryStamp. Under native process concurrency the stamp crosses the IPC channel to the executor; the
 * executor's observations come back only as ExecutionReport through the report channel, never as this
 * object. Transport serializers drop NonSendable stamps: it is never persisted. The id is process-local and never
 * stored in the journal.
 *
 * @internal
 */
final class DeliveryContext
{
    public bool $claimed = false;
    public ?int $executorPid = null;
    public bool $handlerStarted = false;
    public ?ExecutionContext $execution = null;
    /** Executor end of the delivery's own processing (Unix ms). */
    public ?int $executorFinishedAtMs = null;
    /** Receiving process: a report of another executor process was applied, or none was available. */
    public bool $reportApplied = false;
    public bool $reportMissing = false;
    /** Positive native "no handler" decision for this delivery (NoHandlerForMessageException). */
    public bool $noHandler = false;
    /** Journal error/drop deltas observed in the executor for this delivery (from the report). */
    public int $executorJournalErrors = 0;
    public int $executorJournalDropped = 0;
    /** Native message id and inbox consumers of this delivery (binding of the inbox observation). */
    public ?string $messageId = null;
    /** @var list<string> */
    public array $inboxConsumers = [];
    /** Positive native inbox decision (InboxInterface::record() === false) for exactly this delivery. */
    public bool $inboxDuplicate = false;
    public bool $skipRecorded = false;
    /** Scheduler run of the received envelope; carried into a context rebuilt from an executor report. */
    public ?ScheduleRunStamp $schedule = null;

    public function __construct(
        public readonly string $id,
        public readonly string $receiver,
        public readonly int $receivedAtMs,
        public readonly ?string $workerId,
        public readonly int $receiverPid,
        public readonly TrackingDecision $decision,
    ) {
    }

    public function executedElsewhere(): bool
    {
        return $this->receiverPid !== (getmypid() ?: 0);
    }
}
