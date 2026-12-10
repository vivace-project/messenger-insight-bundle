<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Metadata\Tags;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Stamp\StampValues;

/**
 * Report of an executor process to the receiving process under native process concurrency (report channel). Explicit, versioned,
 * size-limited plain array of scalars and lists: no message, Throwable or service
 * objects, no exception texts (the receiving process redacts the native exception itself). Label, tags, payload and
 * handler results are already redacted and limited by the executor's capture. Untracked deliveries carry no execution
 * block. Not a public API.
 *
 * @internal
 */
final readonly class ExecutionReport
{
    public const int VERSION = 1;
    public const int MAX_HANDLERS = 64;

    /** Versioned handler representation (TrackingListener::handlerEnded, reduced execution): allowlist. */
    private const array HANDLER_FIELDS = ['name', 'status', 'run_ms', 'memory_delta', 'error_class', 'result', 'result_truncated'];

    /**
     * @param array<string, mixed>|null $execution
     */
    private function __construct(
        public string $deliveryId,
        public int $executorPid,
        public bool $handlerStarted,
        public ?int $finishedAtMs,
        public int $journalErrors,
        public int $journalDropped,
        public ?array $execution,
        public bool $truncated,
        public int $contradictoryTimes = 0,
        public bool $inboxDuplicate = false,
    ) {
    }

    /**
     * Executor: snapshot of this delivery. Null when the report cannot be kept within $maxBytes even without the
     * optional captures (then the receiving process treats it like a missing report).
     */
    public static function fromDelivery(DeliveryContext $delivery, int $maxBytes): ?self
    {
        $execution = null;
        $context = $delivery->execution;
        if ($delivery->decision->tracked && null !== $context) {
            $execution = [
                'execution_id' => $context->executionId->toRfc4122(),
                'trace_id' => $context->traceId,
                'attempt' => $context->attempt,
                'message_class' => mb_substr($context->messageClass, 0, 255),
                'transport' => self::cut($context->transport, 255),
                'bus' => self::cut($context->bus, 255),
                'redelivery_count' => $context->redeliveryCount,
                'dispatched_at_ms' => self::ms($context->dispatchedAt),
                'queued_at_ms' => self::ms($context->queuedAt),
                'available_at_ms' => self::ms($context->availableAt),
                'received_at_ms' => self::ms($context->receivedAt),
                'started_at_ms' => self::ms($context->startedAt),
                'finished_at_ms' => self::ms($context->finishedAt),
                'wait_ms' => $context->waitMs,
                'queue_latency_ms' => $context->queueLatencyMs,
                'run_ms' => $context->runMs,
                'memory_peak' => $context->memoryPeak,
                'handler_started' => $context->handlerStarted,
                'handlers' => \array_slice($context->handlers, 0, self::MAX_HANDLERS),
                'handlers_truncated' => $context->handlerDetailsTruncated || \count($context->handlers) > self::MAX_HANDLERS,
                'label' => $context->label,
                'tags' => $context->tags,
                'payload' => $context->payload,
                'message_id' => self::cut($context->messageId, 255),
                'correlation_id' => self::cut($context->correlationId, 255),
                'causation_id' => self::cut($context->causationId, 255),
                'worker_id' => $context->workerId,
                'worker' => self::cut($context->worker, 255),
            ];
        }
        $report = new self($delivery->id, $delivery->executorPid ?? (getmypid() ?: 0), $delivery->handlerStarted, $delivery->executorFinishedAtMs, $delivery->executorJournalErrors, $delivery->executorJournalDropped, $execution, false, 0, $delivery->inboxDuplicate);
        if ($report->fits($maxBytes)) {
            return $report;
        }
        if (null === $execution) {
            return null;
        }
        // keep the report within the limit: drop the optional captures first (marked as truncated)
        $execution['payload'] = null === $execution['payload'] ? null : [Normalizer::TRUNCATED => 'report_size'];
        $report = new self($report->deliveryId, $report->executorPid, $report->handlerStarted, $report->finishedAtMs, $report->journalErrors, $report->journalDropped, $execution, true, 0, $report->inboxDuplicate);
        if ($report->fits($maxBytes)) {
            return $report;
        }
        $execution['handlers'] = array_map(static function (array $h): array {
            if (\array_key_exists('result', $h)) {
                unset($h['result']);
                $h['result_truncated'] = true; // marked, never mistaken for a handler without result [tech-decisions/TD-102]
            }

            return $h;
        }, $execution['handlers']);
        $report = new self($report->deliveryId, $report->executorPid, $report->handlerStarted, $report->finishedAtMs, $report->journalErrors, $report->journalDropped, $execution, true, 0, $report->inboxDuplicate);

        return $report->fits($maxBytes) ? $report : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'v' => self::VERSION,
            'delivery_id' => $this->deliveryId,
            'executor_pid' => $this->executorPid,
            'handler_started' => $this->handlerStarted,
            'finished_at_ms' => $this->finishedAtMs,
            'journal_errors' => $this->journalErrors,
            'journal_dropped' => $this->journalDropped,
            'execution' => $this->execution,
            'truncated' => $this->truncated,
            // additive optional field of version 1: positive native inbox decision of the executor
            // [tech-decisions/TD-028]
            'inbox_duplicate' => $this->inboxDuplicate,
        ];
    }

    /**
     * Receiving process: strict reconstruction against the versioned report contract. Null for anything that is not a
     * valid report of exactly this delivery:
     *  - first a bounded structural check (only scalars and arrays, valid UTF-8 in keys and strings, finite numbers,
     *    depth and element budgets): no application code (no __serialize/__sleep of foreign objects) runs before it;
     *  - every required field of version 1 must be present with a valid value; a damaged required value rejects the
     *    report, unknown additional fields are ignored and never taken over;
     *  - stored size, capture limits, handler total budget and the capture policy of the receiving delivery apply;
     *  - the structural check also budgets the cumulative raw bytes of all strings and keys (a lower bound of the stored
     *    size): oversized input is rejected before it is serialized or encoded again;
     *  - handler entries are reduced to the versioned representation; queue differences are taken over only
     *    when they match the queue time rules for the reported points [tech-decisions/TD-031], otherwise they are
     *    unknown.
     * Such data is never attached to a context; a rejected report is handled like a missing one. The
     * cache backend and its deserialization remain an own trust boundary: no protection against arbitrarily
     * manipulated backends is promised. The stored size is measured as serialize() of the default marshaller; custom
     * marshallers may store a different size.
     */
    public static function fromArray(mixed $data, string $expectedDeliveryId, int $maxBytes = 262144, Limits $limits = new Limits(), ?TrackingDecision $receiving = null): ?self
    {
        $nodes = 0;
        $bytes = 0;
        if (!\is_array($data) || !self::plain($data, 0, $nodes, intdiv($maxBytes, 4) + 64, $bytes, $maxBytes)) {
            return null;
        }
        if (self::VERSION !== ($data['v'] ?? null) || $expectedDeliveryId !== ($data['delivery_id'] ?? null) || self::storedSize($data) > $maxBytes) {
            return null;
        }
        $required = ['executor_pid', 'handler_started', 'finished_at_ms', 'journal_errors', 'journal_dropped', 'execution', 'truncated'];
        foreach ($required as $key) {
            if (!\array_key_exists($key, $data)) {
                return null;
            }
        }
        if (!\is_int($data['executor_pid']) || $data['executor_pid'] < 1
            || !\is_bool($data['handler_started']) || !\is_bool($data['truncated'])
            || !self::optionalMs($data['finished_at_ms'])
            || !\is_int($data['journal_errors']) || $data['journal_errors'] < 0
            || !\is_int($data['journal_dropped']) || $data['journal_dropped'] < 0
            || (null !== $data['execution'] && !\is_array($data['execution']))) {
            return null;
        }
        $execution = null;
        $contradictoryTimes = 0;
        if (\is_array($data['execution'])) {
            $execution = self::execution($data['execution'], $data['handler_started'], $limits, $receiving);
            if (null === $execution) {
                return null;
            }
            $contradictoryTimes = self::queueTiming($execution);
        }
        if (null !== $execution && null !== $receiving && !$receiving->tracked) {
            return null; // an untracked delivery never journalizes an execution
        }

        $finishedAtMs = \is_int($data['finished_at_ms']) ? $data['finished_at_ms'] : null; // validated above

        // optional additive field: only exactly true counts, an absent or damaged value is no inbox decision;
        // a delivery whose handlers ran is never a skip
        $inboxDuplicate = true === ($data['inbox_duplicate'] ?? null) && !$data['handler_started'] && null === $execution;

        return new self($expectedDeliveryId, $data['executor_pid'], $data['handler_started'], $finishedAtMs, $data['journal_errors'], $data['journal_dropped'], $execution, $data['truncated'], $contradictoryTimes, $inboxDuplicate);
    }

    /**
     * Queue differences of the queue time rules for the reported wall-clock points (UTC ms): available_at = queued_at +
     * delay
     * is never before queued_at; wait_ms = received_at - queued_at and queue_latency_ms = received_at - available_at,
     * unknown (null) when negative or not determinable. A reported difference is kept only when it equals this
     * definition; a contradictory value becomes unknown - never a false negative or an artificial positive value, never
     * an invented value where none was reported. Wall-clock points stay as observed (plausible clock differences between
     * hosts or a clock jump are no reason to reject a report); run_ms is monotonic and is never derived from them.
     *
     * @param array<string, mixed> $e validated execution block (changed in place)
     *
     * @return int number of reported values that were contradictory and are now unknown
     */
    private static function queueTiming(array &$e): int
    {
        $int = static fn (mixed $v): ?int => \is_int($v) ? $v : null;
        $queued = $int($e['queued_at_ms']);
        $available = $int($e['available_at_ms']);
        $received = $int($e['received_at_ms']);
        $contradictory = 0;
        if (null !== $available && (null === $queued || $available < $queued)) {
            $available = null; // availability derives from the queue point and a non-negative delay
            ++$contradictory;
        }
        $difference = static fn (?int $from): ?int => null !== $from && null !== $received && $received >= $from ? $received - $from : null;
        $expected = ['wait_ms' => $difference($queued), 'queue_latency_ms' => $difference($available)];
        foreach ($expected as $key => $value) {
            $reported = $int($e[$key]);
            if (null !== $reported && $reported !== $value) {
                $e[$key] = null;
                ++$contradictory;
            }
        }
        $e['available_at_ms'] = $available;

        return $contradictory;
    }

    /**
     * Execution block of version 1: required fields strictly validated; returns only the known fields.
     *
     * @param array<mixed> $e
     *
     * @return array<string, mixed>|null
     */
    private static function execution(array $e, bool $reportHandlerStarted, Limits $limits, ?TrackingDecision $receiving): ?array
    {
        $known = ['execution_id', 'trace_id', 'attempt', 'message_class', 'transport', 'bus', 'redelivery_count', 'dispatched_at_ms', 'queued_at_ms', 'available_at_ms', 'received_at_ms', 'started_at_ms', 'finished_at_ms', 'wait_ms', 'queue_latency_ms', 'run_ms', 'memory_peak', 'handler_started', 'handlers', 'handlers_truncated', 'label', 'tags', 'payload', 'message_id', 'correlation_id', 'causation_id', 'worker_id', 'worker'];
        foreach ($known as $key) {
            if (!\array_key_exists($key, $e)) {
                return null; // every field of version 1 is required (null where the value is unknown)
            }
        }
        $handlers = $e['handlers'];
        if (!\is_string($e['execution_id']) || !Uuid::isValid($e['execution_id'])
            || !\is_string($e['trace_id']) || !Uuid::isValid($e['trace_id'])
            || (null !== $e['attempt'] && null === StampValues::attempt($e['attempt']))
            || !\is_string($e['message_class']) || '' === $e['message_class']
            || !\is_bool($e['handler_started']) || $e['handler_started'] !== $reportHandlerStarted
            || !\is_bool($e['handlers_truncated'])
            || !\is_array($handlers) || !array_is_list($handlers) || \count($handlers) > self::MAX_HANDLERS
            || ([] !== $handlers && !$e['handler_started'])
            || !self::withinLimits($e, $limits)) {
            return null;
        }
        $clean = [];
        foreach ($handlers as $handler) {
            if (!\is_array($handler) || !self::validHandler($handler)) {
                return null;
            }
            if (null !== $receiving && \array_key_exists('result', $handler) && !$receiving->captureHandlerResults) {
                return null; // results must not reach the journal against the receiving capture policy
            }
            $clean[] = array_intersect_key($handler, array_flip(self::HANDLER_FIELDS)); // unknown fields never taken over
        }
        $handlers = $clean;
        $e['handlers'] = $clean;
        $handlersSize = Normalizer::encode($handlers);
        if (null === $handlersSize || \strlen($handlersSize) > $limits->handlerDetailsBytes) {
            return null; // handler total budget in addition to the single result limit
        }
        if (null !== $receiving && null !== $e['payload'] && !$receiving->capturePayload) {
            return null; // payload must not reach the journal against the receiving capture policy
        }

        return array_intersect_key($e, array_flip($known));
    }

    /**
     * Bounded structural check before any re-encoding: plain scalars and arrays only, valid UTF-8, finite floats,
     * at most 16 levels, $maxNodes elements and $maxBytes cumulative raw bytes of strings and keys. The
     * raw byte sum is a lower bound of the serialized size, so the budget only rejects reports the final size check
     * would reject as well; it is checked before the UTF-8 scan of a string. References are counted as often as they
     * occur (legitimate reports contain none), so a small serialized structure cannot expand unnoticed; cycles end at
     * the depth limit.
     *
     * @param array<mixed> $value
     */
    private static function plain(array $value, int $depth, int &$nodes, int $maxNodes, int &$bytes, int $maxBytes): bool
    {
        if ($depth > 16) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (++$nodes > $maxNodes) {
                return false;
            }
            if (\is_string($key)) {
                $bytes += \strlen($key);
                if ($bytes > $maxBytes || !mb_check_encoding($key, 'UTF-8')) {
                    return false;
                }
            }
            if (\is_array($item)) {
                if (!self::plain($item, $depth + 1, $nodes, $maxNodes, $bytes, $maxBytes)) {
                    return false;
                }
            } elseif (\is_string($item)) {
                $bytes += \strlen($item);
                if ($bytes > $maxBytes || !mb_check_encoding($item, 'UTF-8')) {
                    return false;
                }
            } elseif (\is_float($item)) {
                if (!is_finite($item)) {
                    return false;
                }
            } elseif (null !== $item && !\is_bool($item) && !\is_int($item)) {
                return false; // objects, resources: never part of a report
            }
        }

        return true;
    }

    /**
     * One entry of the versioned handler representation: name, status, run_ms and error_class are required; a
     * successful handler has no error class, a failed one has one and no result; memory_delta is an integer or null;
     * result_truncated is only ever true.
     *
     * @param array<mixed> $handler
     */
    private static function validHandler(array $handler): bool
    {
        foreach (['name', 'status', 'run_ms', 'error_class'] as $required) {
            if (!\array_key_exists($required, $handler)) {
                return false;
            }
        }
        $error = $handler['error_class'];
        $success = 'success' === $handler['status'];

        return \is_string($handler['name']) && '' !== $handler['name']
            && ($success || 'failed' === $handler['status'])
            && self::optionalNonNegative($handler['run_ms'])
            && ($success ? null === $error : \is_string($error) && '' !== $error)
            && ($success || !\array_key_exists('result', $handler))
            && (null === ($handler['memory_delta'] ?? null) || \is_int($handler['memory_delta']))
            && (!\array_key_exists('result_truncated', $handler) || true === $handler['result_truncated']);
    }

    private static function optionalMs(mixed $value): bool
    {
        return null === $value || null !== StampValues::unixMs($value);
    }

    private static function optionalNonNegative(mixed $value): bool
    {
        return null === $value || ((\is_int($value) || \is_float($value)) && $value >= 0);
    }

    /**
     * Receiving process: takes over the executor's observations; the execution context is rebuilt from scalars.
     */
    public function applyTo(DeliveryContext $delivery): void
    {
        $delivery->claimed = true;
        $delivery->reportApplied = true;
        $delivery->executorPid = $this->executorPid;
        $delivery->handlerStarted = $this->handlerStarted;
        $delivery->executorFinishedAtMs = $this->finishedAtMs;
        $delivery->executorJournalErrors = $this->journalErrors;
        $delivery->executorJournalDropped = $this->journalDropped;
        $delivery->execution = null === $this->execution ? null : $this->context($this->execution, $delivery->decision);
        if (null !== $delivery->execution) {
            $delivery->execution->schedule = $delivery->schedule; // from the receiving process's own envelope
        }
        $delivery->inboxDuplicate = $this->inboxDuplicate && !$this->handlerStarted;
    }

    /**
     * @param array<string, mixed> $e
     */
    private function context(array $e, TrackingDecision $decision): ExecutionContext
    {
        $str = static fn (mixed $v): ?string => \is_string($v) ? $v : null;
        $int = static fn (mixed $v): ?int => \is_int($v) ? $v : null;
        $date = static fn (mixed $v): ?\DateTimeImmutable => \is_int($v) ? Time::fromMs($v) : null;
        $context = new ExecutionContext(
            Uuid::fromString((string) $str($e['execution_id'])),
            (string) $str($e['trace_id']),
            StampValues::attempt($e['attempt'] ?? null), // same range as a native stamp
            DispatchKind::Worker,
            (string) $str($e['message_class']),
            $str($e['transport'] ?? null),
            $date($e['dispatched_at_ms'] ?? null),
            $int($e['redelivery_count'] ?? null),
            0,
            0,
            $decision,
        );
        $context->endHrtime = 0; // run time comes frozen from the executor (hrtime is process-local)
        $context->bus = $str($e['bus'] ?? null);
        $context->queuedAt = $date($e['queued_at_ms'] ?? null);
        $context->availableAt = $date($e['available_at_ms'] ?? null);
        $context->receivedAt = $date($e['received_at_ms'] ?? null);
        $context->startedAt = $date($e['started_at_ms'] ?? null);
        $context->finishedAt = $date($e['finished_at_ms'] ?? null);
        $context->waitMs = $int($e['wait_ms'] ?? null);
        $context->queueLatencyMs = $int($e['queue_latency_ms'] ?? null);
        $context->runMs = $int($e['run_ms'] ?? null);
        $context->memoryPeak = $int($e['memory_peak'] ?? null);
        $context->handlerStarted = true === ($e['handler_started'] ?? null);
        $handlers = [];
        foreach (\is_array($e['handlers'] ?? null) ? $e['handlers'] : [] as $handler) {
            if (\is_array($handler) && \is_string($handler['name'] ?? null)) {
                $handlers[] = array_intersect_key($handler, array_flip(self::HANDLER_FIELDS));
            }
        }
        $context->handlers = $handlers;
        $context->handlerDetailsTruncated = true === ($e['handlers_truncated'] ?? null);
        $context->label = $str($e['label'] ?? null);
        $context->tags = array_values(array_filter(\is_array($e['tags'] ?? null) ? $e['tags'] : [], 'is_string'));
        $context->payload = \is_array($e['payload'] ?? null) ? $e['payload'] : null;
        $context->messageId = $str($e['message_id'] ?? null);
        $context->correlationId = $str($e['correlation_id'] ?? null);
        $context->causationId = $str($e['causation_id'] ?? null);
        $context->workerId = $str($e['worker_id'] ?? null);
        $context->worker = $str($e['worker'] ?? null);

        return $context;
    }

    /**
     * @param array<mixed> $e
     */
    private static function withinLimits(array $e, Limits $limits): bool
    {
        $label = $e['label'] ?? null;
        if (null !== $label && (!\is_string($label) || mb_strlen($label) > $limits->labelLength)) {
            return false;
        }
        $tags = $e['tags'] ?? [];
        if (!\is_array($tags) || !array_is_list($tags)) {
            return false;
        }
        [$valid, $rejected] = Tags::normalize($tags, $limits->maxTags, $limits->tagLength);
        if (0 !== $rejected || \count($valid) !== \count($tags)) {
            return false;
        }
        if (null !== ($e['payload'] ?? null) && (!\is_array($e['payload']) || !self::encodedWithin($e['payload'], $limits->payloadBytes))) {
            return false;
        }
        foreach (\is_array($e['handlers'] ?? null) ? $e['handlers'] : [] as $handler) {
            if (!\is_array($handler) || (\array_key_exists('result', $handler) && !self::encodedWithin($handler['result'], $limits->handlerResultBytes))) {
                return false;
            }
        }
        foreach (['message_class', 'transport', 'bus', 'message_id', 'correlation_id', 'causation_id', 'worker'] as $key) {
            $value = $e[$key] ?? null;
            if (null !== $value && (!\is_string($value) || mb_strlen($value) > 255)) {
                return false;
            }
        }
        foreach (['wait_ms', 'queue_latency_ms', 'run_ms', 'memory_peak', 'redelivery_count'] as $key) {
            $value = $e[$key] ?? null;
            if (null !== $value && (!\is_int($value) || $value < 0)) {
                return false; // contradictory measurement: durations and sizes are never negative
            }
        }
        foreach (['dispatched_at_ms', 'queued_at_ms', 'available_at_ms', 'received_at_ms', 'started_at_ms', 'finished_at_ms'] as $key) {
            $value = $e[$key] ?? null;
            if (null !== $value && null === StampValues::unixMs($value)) {
                return false;
            }
        }
        $workerId = $e['worker_id'] ?? null;

        return null === $workerId || (\is_string($workerId) && Uuid::isValid($workerId));
    }

    /**
     * A failed encoding is a violation, never a size of zero.
     */
    private static function encodedWithin(mixed $value, int $bytes): bool
    {
        $encoded = Normalizer::encode($value);

        return null !== $encoded && \strlen($encoded) <= $bytes;
    }

    private function fits(int $maxBytes): bool
    {
        return self::storedSize($this->toArray()) <= $maxBytes;
    }

    /**
     * Size as the cache stores it: the default marshaller of Symfony Cache uses serialize() (igbinary, if installed,
     * is smaller), so the limit holds for the stored report [tech-decisions/TD-102].
     */
    private static function storedSize(mixed $data): int
    {
        try {
            return \strlen(serialize($data));
        } catch (\Throwable) {
            return \PHP_INT_MAX;
        }
    }

    private static function ms(?\DateTimeImmutable $date): ?int
    {
        return null === $date ? null : Time::toMs($date);
    }

    private static function cut(?string $value, int $length): ?string
    {
        return null === $value ? null : mb_substr($value, 0, $length);
    }
}
