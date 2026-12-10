<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\ExecutionContextStamp;
use Vivace\MessengerInsightBundle\Stamp\ManualRetryStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\StampValues;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;

/**
 * TrackingMiddleware [tech-decisions/TD-029]: after send_message, inbox and chain, directly before handle_message; only
 * reached when
 * the handlers are about to run (not for sending, outbox storage or skips). Opens the execution context (UUIDv7,
 * start time, metadata, optional payload capture) and normalizes the AttemptStamp: attempt n = last valid
 * AttemptStamp + 1, so the handler envelope carries exactly one valid AttemptStamp. The attempt
 * only becomes a business attempt with the first actual handler start.
 *
 * @internal
 */
final class TrackingMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly TrackingPolicy $policy,
        private readonly ContextStore $store,
        private readonly TransactionLevels $levels,
        private readonly MetadataResolver $metadata,
        private readonly CaptureService $capture,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            $envelope = $this->begin($envelope);
        } catch (\Throwable) {
            // fail-open: tracking errors must not stop the business processing
        }

        return $stack->next()->handle($envelope, $stack);
    }

    private function begin(Envelope $envelope): Envelope
    {
        $kind = DispatchKind::of($envelope);
        $depth = $this->store->depth();
        $delivery = DispatchKind::Worker === $kind ? $this->store->deliveryAt($depth) : null;
        if (DispatchKind::Worker === $kind && null === $delivery) {
            return $envelope; // not tracked at receive, or not claimed by this dispatch
        }
        $decision = $delivery->decision ?? $this->policy->decide($envelope, $kind);
        if (!$decision->tracked) {
            return $envelope;
        }

        $message = $envelope->getMessage();
        $transport = DispatchKind::DirectSync === $kind ? null : $envelope->last(ReceivedStamp::class)?->getTransportName();
        $previous = self::lastValidAttempt($envelope);
        if (DispatchKind::SyncTransport === $kind) {
            // sync:// retries run inside one outer dispatch; after a raw exception the transport retries with the
            // envelope it had before: the attempt is kept in the outer frame per transport
            $previous = max($previous, $this->store->syncAttempt($depth - 1, (string) $transport));
        }
        $trace = TraceStamp::lastValid($envelope); // last valid value
        if (null === $trace) {
            $trace = new TraceStamp(Uuid::v7()->toRfc4122(), null);
            if ($this->policy->autoTraceFor($transport)) {
                $envelope = $envelope->withoutAll(TraceStamp::class)->with($trace);
            }
        } elseif ($trace !== $envelope->last(TraceStamp::class) && $this->policy->autoTraceFor($transport)) {
            $envelope = $envelope->withoutAll(TraceStamp::class)->with($trace);
        }
        $attempt = StampValues::nextAttempt($previous); // null: not representable, stamps stay unchanged
        $context = new ExecutionContext(
            Uuid::v7(),
            $trace->traceId,
            $attempt,
            $kind,
            $message::class,
            $transport,
            null === $trace->dispatchedAtMs ? null : Time::fromMs($trace->dispatchedAtMs),
            $envelope->last(RedeliveryStamp::class)?->getRetryCount(),
            $depth,
            hrtime(true),
            $decision,
        );
        $context->bus = $envelope->last(BusNameStamp::class)?->getBusName();
        $context->messageId = $envelope->last(MessageIdStamp::class)?->getId();
        $context->correlationId = $envelope->last(CorrelationStamp::class)?->getId();
        $context->causationId = $envelope->last(CausationStamp::class)?->getId();
        // the reserved tag retry:manual only from the Insight retry integration, for exactly the attempt
        // its ManualRetryStamp marks (not for following automatic retries of the same envelope)
        $manual = $envelope->last(ManualRetryStamp::class);
        $technical = null !== $manual && $manual->marks($attempt) ? ['retry:manual'] : [];
        // scheduler tags and fields only from the run stamp of the Insight scheduler integration
        $schedule = $envelope->last(ScheduleRunStamp::class);
        if (null !== $schedule && $schedule->isValid()) {
            $context->schedule = $schedule;
            $technical = [...$technical, ...$schedule->tags()];
        }
        $metadata = $this->metadata->resolve($envelope, $transport, $context->bus, $technical);
        $context->label = $metadata['label'];
        $context->tags = $metadata['tags'];
        if ($decision->capturePayload) {
            $context->payload = $this->capture->payload($message, new CaptureContext(CaptureType::Payload, $message::class, null, $transport, $context->bus));
        }

        if (null !== $delivery) {
            QueueTiming::apply($context, $envelope, $delivery->receivedAtMs, $delivery->receiver);
            $context->workerId = $delivery->workerId;
            $context->worker = WorkerIdentity::label($delivery->receiverPid, $delivery->executorPid);
            $delivery->execution = $context; // the delivery carries the execution to the outcome observation
        } else {
            $outer = $this->store->currentDelivery();
            if (null !== $outer && $outer->claimed) {
                // a synchronous execution nested in a worker delivery of this process belongs to that worker
                $context->workerId = $outer->workerId;
                $context->worker = WorkerIdentity::label($outer->receiverPid, $outer->executorPid);
            }
            $context->dependsOn = TransactionLevels::dependencies($this->store->entryLevels($depth), $this->levels->snapshot());
            if (DispatchKind::SyncTransport === $kind && null !== $attempt) {
                $this->store->setSyncAttempt($depth - 1, (string) $transport, $attempt);
            }
            $this->store->setExecution($depth, $context);
            $envelope = $envelope->withoutAll(ExecutionContextStamp::class)->with(new ExecutionContextStamp($context));
        }

        return null === $attempt ? $envelope : $envelope->withoutAll(AttemptStamp::class)->with(new AttemptStamp($attempt));
    }

    public static function lastValidAttempt(Envelope $envelope): int
    {
        foreach (array_reverse($envelope->all(AttemptStamp::class)) as $stamp) {
            if ($stamp->isValid()) {
                return $stamp->attempt;
            }
        }

        return 0;
    }
}
