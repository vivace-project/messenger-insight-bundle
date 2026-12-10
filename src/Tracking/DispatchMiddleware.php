<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Scheduling\RunIds;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Stamp\ExecutionContextStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;

/**
 * Outer Insight middleware of every bus (placed before the application's bus middleware such as doctrine_transaction,
 * without reordering any other middleware):
 *  - adds the TraceStamp at the original dispatch (no execution; no attempt; auto_trace);
 *  - opens one dispatch frame per bus dispatch [tech-decisions/TD-036] with the connection-level transaction snapshot;
 *  - claims a received worker delivery for the executing process and freezes its own processing end there;
 *  - under native process concurrency publishes the executor's report through the report channel, on success and on failure;
 *  - finishes synchronous executions after the whole stack incl. transaction commit (SyncCompletion v2).
 * Exceptions of the business processing pass through unchanged; tracking errors never stop the processing.
 *
 * @internal
 */
final class DispatchMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly TrackingPolicy $policy,
        private readonly ContextStore $store,
        private readonly SyncCompletion $completion,
        private readonly TransactionLevels $levels,
        private readonly ExecutionReportChannel $reports,
        private readonly ExecutionRecorder $recorder,
        private readonly TrackingDiagnostics $diagnostics,
        private readonly int $reportMaxBytes = 262144,
        private readonly bool $captureMemory = true,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?RunIds $runIds = null,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $envelope = $this->withTrace($envelope);
        try {
            $levels = $this->levels->snapshot();
        } catch (\Throwable) {
            $levels = [];
        }
        $depth = $this->store->enter($levels);
        $delivery = $this->claim($envelope, $depth);

        try {
            $result = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            $this->finish($depth, $delivery, $e);
            $this->store->leave($depth);
            $this->publish($delivery);

            throw $e;
        }
        $this->finish($depth, $delivery, null);
        $this->store->leave($depth);
        $this->publish($delivery);

        return null === $delivery ? $result->withoutAll(ExecutionContextStamp::class) : $result;
    }

    private function withTrace(Envelope $envelope): Envelope
    {
        try {
            if (null !== $envelope->last(ReceivedStamp::class)) {
                return $envelope;
            }
            $envelope = $this->withoutForeignRunStamps($envelope);
            $trace = TraceStamp::lastValid($envelope); // last valid value
            if (null !== $trace && $trace !== $envelope->last(TraceStamp::class)) {
                return $envelope->withoutAll(TraceStamp::class)->with($trace);
            }
            if (null !== $trace || !$this->policy->wantsTrace($envelope)) {
                return $envelope;
            }

            return $envelope->withoutAll(TraceStamp::class)->with(new TraceStamp(Uuid::v7()->toRfc4122(), Time::nowMs()));
        } catch (\Throwable) {
            return $envelope;
        }
    }

    /**
     * A ScheduleRunStamp at an original dispatch is only kept when the Insight scheduler integration of this process
     * issued it (manual trigger): ordinary application code cannot fake a scheduler run or its reserved tags
     * [tech-decisions/TD-110]. Received envelopes keep their stamps (transport policy).
     */
    private function withoutForeignRunStamps(Envelope $envelope): Envelope
    {
        $stamps = $envelope->all(ScheduleRunStamp::class);
        if ([] === $stamps) {
            return $envelope;
        }
        $issued = array_values(array_filter($stamps, fn (ScheduleRunStamp $stamp): bool => null !== $this->runIds && $this->runIds->isIssued($stamp)));

        return \count($issued) === \count($stamps) ? $envelope : $envelope->withoutAll(ScheduleRunStamp::class)->with(...$issued);
    }

    /**
     * The first dispatch of a received envelope in the executing process claims its delivery (sequential worker: the
     * receiving process's own object; process concurrency: the executor's copy).
     */
    private function claim(Envelope $envelope, int $depth): ?DeliveryContext
    {
        try {
            $delivery = $envelope->last(DeliveryStamp::class)?->delivery;
            if (null === $delivery || $delivery->claimed || null === $envelope->last(ReceivedStamp::class)) {
                return null;
            }
            $delivery->claimed = true;
            $delivery->executorPid = getmypid() ?: null;
            $delivery->executorJournalErrors = $this->recorder->journalErrors;
            $delivery->executorJournalDropped = $this->recorder->journalDropped;
            $this->store->setDelivery($depth, $delivery);

            return $delivery;
        } catch (\Throwable) {
            return null;
        }
    }

    private function finish(int $depth, ?DeliveryContext $delivery, ?\Throwable $error): void
    {
        try {
            $context = $this->store->executionAt($depth);
            if (null !== $context && !$context->recorded && DispatchKind::Worker !== $context->kind) {
                if (DispatchKind::SyncTransport === $context->kind && null !== $error) {
                    // sync:// decides about a retry afterwards (SyncMessageFailedEvent), outside of this frame
                    $this->store->stashSyncFailure($depth - 1, (string) $context->transport, $context);
                } elseif ($context->handlerStarted) {
                    $this->completion->complete($context, null === $error ? null : \Vivace\MessengerInsightBundle\Journal\Outcome::Failed, $error, $depth);
                }
            }
        } catch (\Throwable $e) {
            try {
                $this->logger?->warning('Messenger Insight could not finish a synchronous execution.', ['error_category' => $e::class]);
            } catch (\Throwable) {
                // a failing logger never reaches the business dispatch
            }
        }
        try {
            $this->completion->flush($depth, $error);
        } catch (\Throwable) {
        }
        if (null === $delivery) {
            return;
        }
        try {
            $delivery->execution?->freezeEnd($this->captureMemory);
            $delivery->executorFinishedAtMs = Time::nowMs();
            if ($delivery->executedElsewhere()) {
                $delivery->executorJournalErrors = $this->recorder->journalErrors - $delivery->executorJournalErrors;
                $delivery->executorJournalDropped = $this->recorder->journalDropped - $delivery->executorJournalDropped;
            } else {
                $delivery->executorJournalErrors = $delivery->executorJournalDropped = 0;
            }
        } catch (\Throwable) {
        }
    }

    private function publish(?DeliveryContext $delivery): void
    {
        if (null === $delivery || !$delivery->executedElsewhere()) {
            return; // sequential worker: no report channel needed [tech-decisions/TD-044]
        }
        try {
            $report = ExecutionReport::fromDelivery($delivery, $this->reportMaxBytes);
            if (null === $report) {
                ++$this->diagnostics->reportsTooLarge;

                return;
            }
            $this->reports->publish($report);
        } catch (\Throwable) {
        }
    }
}
