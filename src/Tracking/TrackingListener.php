<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\HandlerFailureEvent;
use Symfony\Component\Messenger\Event\HandlerStartingEvent;
use Symfony\Component\Messenger\Event\HandlerSuccessEvent;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\SyncMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Capture\ClassName;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\ExecutionContextStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\StampValues;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Transport\TransportRedaction;

/**
 * Native capture points of Symfony Messenger 8.2:
 *  - WorkerMessageReceivedEvent (receiving process): delivery context with receive time, worker and tracking
 *    decision in the NonSendable DeliveryStamp; no execution, no attempt yet;
 *  - Handler*Event (executing process): handler start/end, run time, indicative memory, optional result capture;
 *  - WorkerMessageFailedEvent, early listener (before the native retry listener): AttemptStamp after raw exceptions,
 *    EnqueueStamp for the regular retry; late listener (after retry/failure forwarding): retrying or failed;
 *  - WorkerMessageHandledEvent, late listener: handled;
 *  - SendMessageToTransportsEvent: transport redaction of the label and tags stamps for every send (independent    of
 *    tracking); EnqueueStamp for direct sends and outbox relays, not for pure outbox storage [tech-decisions/TD-031];
 *  - WorkerMessageHandledEvent with a positive inbox decision of this delivery: skip record;
 *  - SyncMessageFailedEvent: sync:// retry decision.
 * Under process concurrency the receiving process takes the executor report from the report channel; without report a reduced
 * execution only with a positive handler proof (HandlerFailedException), otherwise none (unclassified counter).
 * Relative order to the native listeners is binding; the exact priority values are no public API.
 *
 * @internal
 */
final class TrackingListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly TrackingPolicy $policy,
        private readonly ContextStore $store,
        private readonly ExecutionFinisher $finisher,
        private readonly SyncCompletion $completion,
        private readonly ExecutionReportChannel $reports,
        private readonly CaptureService $capture,
        private readonly WorkerIdentity $worker,
        private readonly TrackingDiagnostics $diagnostics,
        private readonly bool $captureMemory = true,
        private readonly ?TransportRedaction $transportRedaction = null,
        private readonly ?MetadataResolver $metadata = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            HandlerStartingEvent::class => 'onHandlerStarting',
            HandlerSuccessEvent::class => 'onHandlerSuccess',
            HandlerFailureEvent::class => 'onHandlerFailure',
            WorkerStartedEvent::class => 'onWorkerStarted',
            WorkerRunningEvent::class => 'onWorkerRunning',
            WorkerMessageReceivedEvent::class => ['onReceived', 0],
            SendMessageToTransportsEvent::class => ['onSend', 0],
            WorkerMessageFailedEvent::class => [['onFailedEarly', 200], ['onFailedLate', -200]],
            WorkerMessageHandledEvent::class => ['onHandled', -200],
            SyncMessageFailedEvent::class => ['onSyncTransportFailed', 0],
        ];
    }

    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        $this->worker->restart();
    }

    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        $this->reports->pruneIfDue();
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        try {
            $envelope = $event->getEnvelope();
            $decision = $this->policy->decide($envelope, DispatchKind::Worker);
            if (!$decision->tracked) {
                return; // untracked: no individual context (only the worker counters)
            }
            $delivery = new DeliveryContext(bin2hex(random_bytes(16)), $event->getReceiverName(), Time::nowMs(), $this->worker->id(), getmypid() ?: 0, $decision);
            // binding data of a later inbox observation: the native inbox records under the receiving transport or,
            // for a failure transport retry, under the original receiver (InboxMiddleware)
            $delivery->messageId = $envelope->last(MessageIdStamp::class)?->getId();
            $delivery->inboxConsumers = array_values(array_unique(array_filter([$event->getReceiverName(), $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName()], is_string(...))));
            $schedule = $envelope->last(ScheduleRunStamp::class);
            $delivery->schedule = null !== $schedule && $schedule->isValid() ? $schedule : null;
            ++$this->diagnostics->deliveries;
            $event->addStamps(new DeliveryStamp($delivery));
        } catch (\Throwable) {
        }
    }

    public function onHandlerStarting(HandlerStartingEvent $event): void
    {
        try {
            $delivery = $event->envelope->last(DeliveryStamp::class)?->delivery;
            if (null !== $delivery) {
                $delivery->handlerStarted = true;
            }
            $context = self::contextOf($event->envelope);
            if (null === $context) {
                return;
            }
            $context->handlerStarted = true;
            $context->startedAt ??= Time::now();
            $context->handlerStarts[$event->handlerDescriptor->getName()] = [hrtime(true), $this->captureMemory ? memory_get_usage() : null];
        } catch (\Throwable) {
        }
    }

    public function onHandlerSuccess(HandlerSuccessEvent $event): void
    {
        $this->handlerEnded($event->envelope, $event->handlerDescriptor->getName(), null);
    }

    public function onHandlerFailure(HandlerFailureEvent $event): void
    {
        $this->handlerEnded($event->envelope, $event->handlerDescriptor->getName(), $event->exception);
    }

    public function onSend(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();
        if (null !== $this->transportRedaction) {
            try {
                $redacted = $this->transportRedaction->apply($envelope, $envelope->last(BusNameStamp::class)?->getBusName());
            } catch (\Throwable) {
                // never an unfiltered value in a transport: without a reliable redaction both stamps go
                $redacted = $envelope->withoutAll(LabelStamp::class)->withoutAll(TagsStamp::class);
            }
            if ($redacted !== $envelope) {
                $event->setEnvelope($envelope = $redacted);
            }
        }
        try {
            // outbox relay: the forwarding into the business target transport is the relevant send;
            // a relay never creates an execution or an attempt (the handlers do not run)
            $relay = null !== $envelope->last(ReceivedStamp::class) && null !== $envelope->last(OutboxStamp::class);
            $senders = $event->getSenders();
            // with a RedeliveryStamp (retry or redispatch) an OutboxSender sends directly into the target: no storage
            if (!$relay && null === $envelope->last(RedeliveryStamp::class) && [] !== $senders && array_all($senders, static fn (object $sender): bool => $sender instanceof OutboxSender)) {
                return; // stored in the outbox only, not yet in the business target transport [tech-decisions/TD-031]
            }
            if (!$this->policy->decide($envelope, DispatchKind::Worker)->tracked) {
                return;
            }
            $event->setEnvelope($envelope->withoutAll(EnqueueStamp::class)->with(new EnqueueStamp(Time::nowMs())));
        } catch (\Throwable) {
        }
    }

    public function onFailedEarly(WorkerMessageFailedEvent $event): void
    {
        try {
            $envelope = $event->getEnvelope();
            $this->resolveDelivery($envelope, $event->getThrowable());
            $delivery = $envelope->last(DeliveryStamp::class)?->delivery;
            if (null !== $delivery && self::isNoHandler($event->getThrowable())) {
                $delivery->noHandler = true; // positive native decision
                ++$this->diagnostics->noHandlerDeliveries;
            }
            $context = self::contextOf($envelope);
            if (null !== $context && $context->handlerStarted && null !== $context->attempt
                && TrackingMiddleware::lastValidAttempt($envelope) !== $context->attempt) {
                // raw (not envelope-aware) exceptions and process concurrency return the envelope without the
                // attempt's stamp: append the attempt before the native retry listener (append-only)
                $event->addStamps(new AttemptStamp($context->attempt));
                $trace = $envelope->last(TraceStamp::class);
                if ((null === $trace || !$trace->isValid()) && $this->policy->autoTraceFor($context->transport)) {
                    // the trace generated for this attempt continues with the attempt
                    $event->addStamps(new TraceStamp($context->traceId, null === $context->dispatchedAt ? null : Time::toMs($context->dispatchedAt)));
                }
            }
            if (null !== $delivery && null === $envelope->last(OutboxStamp::class)) {
                // the next send of this business message (regular retry, or the failure transport from which a manual
                // retry consumes it) starts now [tech-decisions/TD-031]. willRetry() is not known yet at this early
                // point: the native
                // retry listener decides later. Never for relay retries (OutboxStamp).
                $event->addStamps(new EnqueueStamp(Time::nowMs()));
            }
        } catch (\Throwable) {
        }
    }

    public function onFailedLate(WorkerMessageFailedEvent $event): void
    {
        $this->observeOutcome($event->getEnvelope(), $event->willRetry() ? Outcome::Retrying : Outcome::Failed, $event->getThrowable());
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $this->observeOutcome($event->getEnvelope(), Outcome::Handled, null);
    }

    public function onSyncTransportFailed(SyncMessageFailedEvent $event): void
    {
        try {
            $context = $event->getEnvelope()->last(ExecutionContextStamp::class)->context
                ?? $this->store->takeSyncFailure($this->store->depth(), $event->getTransportName());
            if (null === $context || $context->recorded || DispatchKind::SyncTransport !== $context->kind || !$context->handlerStarted) {
                return;
            }
            $this->completion->complete($context, $event->willRetry() ? Outcome::Retrying : Outcome::Failed, $event->getThrowable(), $context->depth);
        } catch (\Throwable) {
        }
    }

    private function observeOutcome(Envelope $envelope, Outcome $outcome, ?\Throwable $error): void
    {
        try {
            $this->resolveDelivery($envelope, $error);
            $delivery = $envelope->last(DeliveryStamp::class)?->delivery;
            if (null === $delivery) {
                return;
            }
            $context = $delivery->execution;
            if (null !== $context && $context->handlerStarted) {
                $this->finisher->finish($context, $outcome, $error);
            } elseif ($delivery->inboxDuplicate && Outcome::Handled === $outcome && !$delivery->handlerStarted) {
                // positive native inbox decision of this delivery, recorded at the observed successful worker end
                $this->recordSkip($envelope, $delivery);
            } elseif ($delivery->reportMissing && !$delivery->noHandler) {
                // process concurrency without report and without positive handler proof: no execution
                $this->diagnostics->unclassified($outcome->value);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Receiving process under process concurrency: the DeliveryStamp is the receiving process's own instance, not
     * claimed here. Take over the executor's report; without report and with a HandlerFailedException (positive
     * handler proof) a reduced execution; otherwise nothing is invented.
     */
    private function resolveDelivery(Envelope $envelope, ?\Throwable $error): void
    {
        $delivery = $envelope->last(DeliveryStamp::class)?->delivery;
        if (null === $delivery || $delivery->claimed || $delivery->reportApplied || $delivery->reportMissing) {
            return;
        }
        $report = $this->reports->take($delivery->id, $delivery->decision);
        if (null !== $report) {
            $report->applyTo($delivery);

            return;
        }
        $delivery->reportMissing = true;
        if ($error instanceof HandlerFailedException && $delivery->decision->tracked) {
            $delivery->handlerStarted = true;
            $delivery->execution = $this->reducedExecution($envelope, $delivery, $error);
            ++$this->diagnostics->reducedExecutions;
        }
    }

    private function reducedExecution(Envelope $envelope, DeliveryContext $delivery, HandlerFailedException $error): ExecutionContext
    {
        $trace = $envelope->last(TraceStamp::class);
        $context = new ExecutionContext(
            Uuid::v7(),
            null !== $trace && $trace->isValid() ? $trace->traceId : Uuid::v7()->toRfc4122(),
            StampValues::nextAttempt(TrackingMiddleware::lastValidAttempt($envelope)),
            DispatchKind::Worker,
            $envelope->getMessage()::class,
            $envelope->last(ReceivedStamp::class)?->getTransportName(),
            null === $trace?->dispatchedAtMs ? null : Time::fromMs($trace->dispatchedAtMs),
            $envelope->last(RedeliveryStamp::class)?->getRetryCount(),
            0,
            hrtime(true),
            $delivery->decision,
        );
        $context->handlerStarted = true;
        $context->reduced = true;
        foreach ($error->getWrappedExceptions() as $handler => $exception) {
            $context->handlers[] = ['name' => (string) $handler, 'status' => 'failed', 'run_ms' => null, 'error_class' => ClassName::of($exception)];
        }
        $context->bus = $envelope->last(BusNameStamp::class)?->getBusName();
        $context->messageId = $envelope->last(MessageIdStamp::class)?->getId();
        $context->correlationId = $envelope->last(CorrelationStamp::class)?->getId();
        $context->causationId = $envelope->last(CausationStamp::class)?->getId();
        $context->workerId = $delivery->workerId;
        $context->worker = WorkerIdentity::label($delivery->receiverPid, null); // executor unknown: no false process
        QueueTiming::apply($context, $envelope, $delivery->receivedAtMs, $delivery->receiver);
        $context->endHrtime = 0;
        $context->finishedAt = Time::now();

        return $context;
    }

    /**
     * Inbox skip record [tech-decisions/TD-030]: own execution id, attempt null, no handlers, no start, run time,
     * memory or queue
     * times; received and finished set; an existing valid Insight trace is taken over, otherwise a new trace (no
     * historical trace lookup). Tracking exclusions apply (only tracked deliveries carry a delivery context).
     */
    private function recordSkip(Envelope $envelope, DeliveryContext $delivery): void
    {
        if (!$delivery->decision->tracked || $delivery->skipRecorded) {
            return;
        }
        $delivery->skipRecorded = true;
        $trace = TraceStamp::lastValid($envelope);
        $context = new ExecutionContext(
            Uuid::v7(),
            $trace->traceId ?? Uuid::v7()->toRfc4122(),
            null,
            DispatchKind::Worker,
            $envelope->getMessage()::class,
            $delivery->receiver,
            null === $trace?->dispatchedAtMs ? null : Time::fromMs($trace->dispatchedAtMs),
            $envelope->last(RedeliveryStamp::class)?->getRetryCount(),
            0,
            hrtime(true),
            $delivery->decision,
        );
        $context->skipReason = 'inbox_duplicate';
        $context->bus = $envelope->last(BusNameStamp::class)?->getBusName();
        $context->messageId = $envelope->last(MessageIdStamp::class)?->getId();
        $context->correlationId = $envelope->last(CorrelationStamp::class)?->getId();
        $context->causationId = $envelope->last(CausationStamp::class)?->getId();
        $context->workerId = $delivery->workerId;
        $context->worker = WorkerIdentity::label($delivery->receiverPid, $delivery->executorPid);
        $context->receivedAt = Time::fromMs($delivery->receivedAtMs);
        $context->finishedAt = null === $delivery->executorFinishedAtMs ? Time::now() : Time::fromMs($delivery->executorFinishedAtMs);
        // a duplicate of a scheduled message is a line of the same run, with its technical scheduler tags
        $context->schedule = $delivery->schedule;
        if (null !== $this->metadata) {
            try {
                $metadata = $this->metadata->resolve($envelope, $delivery->receiver, $context->bus, $delivery->schedule?->tags() ?? []);
                $context->label = $metadata['label'];
                $context->tags = $metadata['tags'];
            } catch (\Throwable) {
                // a skip without metadata rather than none
            }
        }
        ++$this->diagnostics->inboxSkips;
        $this->finisher->finish($context, Outcome::Skipped, null);
    }

    private function handlerEnded(Envelope $envelope, string $handler, ?\Throwable $error): void
    {
        try {
            $context = self::contextOf($envelope);
            if (null === $context) {
                return;
            }
            [$start, $memory] = $context->handlerStarts[$handler] ?? [hrtime(true), null];
            $entry = [
                'name' => $handler,
                'status' => null === $error ? 'success' : 'failed',
                'run_ms' => round((hrtime(true) - $start) / 1_000_000, 3),
                'memory_delta' => null === $memory ? null : memory_get_usage() - $memory,
                'error_class' => null === $error ? null : ClassName::of($error),
            ];
            $limit = $this->capture->limits()->handlerDetailsBytes;
            if ($context->handlerDetailsTruncated || $context->handlerDetailsBytes >= $limit) {
                $context->handlerDetailsTruncated = true; // budget exhausted: neither entry nor result is collected

                return;
            }
            if (null === $error && $context->decision->captureHandlerResults) {
                $result = null;
                foreach (array_reverse($envelope->all(HandledStamp::class)) as $stamp) {
                    if ($stamp->getHandlerName() === $handler) {
                        $result = $stamp->getResult();
                        break;
                    }
                }
                $captured = $this->capture->handlerResult($result, new CaptureContext(CaptureType::HandlerResult, $context->messageClass, explode('::', $handler)[0], $context->transport, $context->bus));
                if (null !== $captured) {
                    $entry['result'] = $captured['value'];
                    if ($captured['truncated']) {
                        $entry['result_truncated'] = true;
                    }
                }
            }
            $size = \strlen(Normalizer::encode($entry) ?? '') + 1;
            if (isset($entry['result']) && $context->handlerDetailsBytes + $size > $limit) {
                unset($entry['result']); // the result does not fit the remaining total budget: entry without it
                $entry['result_truncated'] = true;
                $size = \strlen(Normalizer::encode($entry) ?? '') + 1;
            }
            if ($context->handlerDetailsBytes + $size > $limit) {
                $context->handlerDetailsTruncated = true;

                return;
            }
            $context->handlerDetailsBytes += $size;
            $context->handlers[] = $entry;
        } catch (\Throwable) {
        }
    }

    private static function contextOf(Envelope $envelope): ?ExecutionContext
    {
        return $envelope->last(ExecutionContextStamp::class)->context ?? $envelope->last(DeliveryStamp::class)?->delivery->execution;
    }

    private static function isNoHandler(\Throwable $error): bool
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof NoHandlerForMessageException) {
                return true;
            }
        }

        return false;
    }
}
