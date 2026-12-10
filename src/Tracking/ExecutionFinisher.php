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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Capture\ClassName;
use Vivace\MessengerInsightBundle\Event\ExecutionRecordedEvent;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Metadata\Tags;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;

/**
 * Turns a finished ExecutionContext into exactly one journal record: error capture in the recording process
 * (under process concurrency the receiving process redacts the native exception), handler detail limits,
 * then the recorder; ExecutionRecordedEvent only after confirmed persistence, every listener isolated.
 *
 * @internal
 */
final class ExecutionFinisher
{
    public function __construct(
        private readonly ExecutionRecorder $recorder,
        private readonly CaptureService $capture,
        private readonly TrackingDiagnostics $diagnostics,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly ?string $applicationVersion = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function finish(ExecutionContext $context, Outcome $outcome, ?\Throwable $error): void
    {
        if ($context->recorded) {
            return;
        }
        $context->recorded = true;
        if (!$context->handlerStarted && null === $context->skipReason) {
            return; // no positive handler start: no execution [tech-decisions/TD-026]
        }
        ++$this->diagnostics->executionsFinished;
        try {
            $record = $this->build($context, $outcome, $error);
        } catch (\Throwable $e) {
            ++$this->diagnostics->recordBuildFailures;
            try {
                $this->logger?->warning('Messenger Insight could not build a journal record.', ['execution_id' => $context->executionId->toRfc4122(), 'error_category' => $e::class]);
            } catch (\Throwable) {
            }

            return;
        }
        if (!$this->recorder->record($record)->persisted()) {
            return;
        }
        ++$this->diagnostics->executionsPersisted;
        $this->dispatch(new ExecutionRecordedEvent(
            $record->executionId->toRfc4122(),
            $record->traceId->toRfc4122(),
            $record->attempt,
            $record->messageClass,
            $record->outcome,
            $record->executionMode,
            $record->transport,
            $record->bus,
            $record->label,
            $record->tags,
            $record->finishedAt,
            $record->runMs,
            $record->errorClass,
        ));
    }

    public function build(ExecutionContext $c, Outcome $outcome, ?\Throwable $error): ExecutionRecord
    {
        $error = $this->capture->error($error, new CaptureContext(CaptureType::Exception, $c->messageClass, null, $c->transport, $c->bus));

        return new ExecutionRecord(
            executionId: $c->executionId,
            traceId: Uuid::fromString($c->traceId),
            attempt: $c->attempt,
            messageClass: $this->name(ClassName::display($c->messageClass), 255) ?? '',
            executionMode: $c->mode(),
            outcome: $outcome,
            finishedAt: $c->finishedAt ?? Time::now(),
            messageId: $this->identifier($c->messageId, 64),
            correlationId: $this->identifier($c->correlationId, 64),
            causationId: $this->identifier($c->causationId, 64),
            label: $c->label,
            tags: $c->tags,
            tagPath: Tags::path($c->tags),
            bus: $this->name($c->bus, 64),
            transport: $this->name($c->transport, 64),
            skipReason: $c->skipReason,
            dispatchedAt: $c->dispatchedAt,
            queuedAt: $c->queuedAt,
            availableAt: $c->availableAt,
            receivedAt: $c->receivedAt,
            startedAt: $c->reduced ? null : $c->startedAt,
            waitMs: $c->waitMs,
            queueLatencyMs: $c->queueLatencyMs,
            runMs: $c->reduced || null !== $c->skipReason ? null : $c->runMs,
            memoryPeak: $c->reduced || null !== $c->skipReason ? null : $c->memoryPeak,
            workerId: null !== $c->workerId && Uuid::isValid($c->workerId) ? Uuid::fromString($c->workerId) : null,
            worker: $this->name($c->worker, 128),
            errorClass: $this->name($error['class'], 255),
            errorMessage: $error['message'],
            errorDetails: $error['details'],
            handlers: $this->handlers($c),
            payload: $c->payload,
            redeliveryCount: $c->redeliveryCount,
            applicationVersion: $this->name($this->applicationVersion, 128),
            scheduleRunId: null === $c->schedule ? null : Uuid::fromString($c->schedule->runId),
            scheduleName: $c->schedule?->scheduleName,
            scheduleTaskId: $c->schedule?->taskId,
            scheduleTriggeredAt: null === $c->schedule ? null : Time::fromMs($c->schedule->triggeredAtMs),
            scheduleManual: $c->schedule->manual ?? false,
        );
    }

    /**
     * Handler details within the total limit (128 KiB) including every truncation mark: results are
     * removed from the end first (marked per entry), then entries are cut and the list ends with an explicit marker
     * whose size is part of the limit.
     *
     * @return list<array<string, mixed>>
     */
    private function handlers(ExecutionContext $c): array
    {
        $handlers = array_values($c->handlers);
        $limit = $this->capture->limits()->handlerDetailsBytes;
        $size = static fn (array $h): int => \strlen(Normalizer::encode($h) ?? '');
        for ($i = \count($handlers) - 1; $i >= 0 && $size($handlers) > $limit; --$i) {
            if (\array_key_exists('result', $handlers[$i])) {
                unset($handlers[$i]['result']);
                $handlers[$i]['result_truncated'] = true;
            }
        }
        if ($c->handlerDetailsTruncated || $size($handlers) > $limit) {
            $marker = [Normalizer::TRUNCATED => true];
            while ([] !== $handlers && $size([...$handlers, $marker]) > $limit) {
                array_pop($handlers);
            }
            $c->handlerDetailsTruncated = true;
            $handlers[] = $marker;
        }

        return $handlers;
    }

    private function dispatch(ExecutionRecordedEvent $event): void
    {
        if (null === $this->dispatcher) {
            return;
        }
        try {
            $listeners = $this->dispatcher->getListeners(ExecutionRecordedEvent::class);
        } catch (\Throwable) {
            return;
        }
        foreach ($listeners as $listener) {
            try {
                $listener($event, ExecutionRecordedEvent::class, $this->dispatcher);
            } catch (\Throwable $e) {
                ++$this->diagnostics->eventListenerFailures;
                try {
                    $this->logger?->error('Messenger Insight event listener failed.', ['event' => ExecutionRecordedEvent::class, 'error_category' => $e::class]);
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * Native identifiers (VARCHAR(64)) are never shortened: a truncated id could equal another message's id
     * (false identity in flows and filters). Not representable → null, counted.
     */
    private function identifier(?string $value, int $length): ?string
    {
        if (null === $value || (mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $length)) {
            return $value;
        }
        ++$this->diagnostics->identifiersNotRepresentable; // too long or invalid UTF-8

        return null;
    }

    /**
     * Names are cut to their column length and the cut is counted, so it is never silent.
     */
    private function name(?string $value, int $length): ?string
    {
        if (null !== $value && !mb_check_encoding($value, 'UTF-8')) {
            $value = mb_scrub($value, 'UTF-8'); // utf8mb4 columns reject invalid UTF-8
        }
        if (null === $value || mb_strlen($value) <= $length) {
            return $value;
        }
        ++$this->diagnostics->namesTruncated;

        return mb_substr($value, 0, $length);
    }
}
