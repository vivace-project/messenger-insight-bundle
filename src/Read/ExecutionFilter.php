<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Metadata\Tags;

/**
 * Filter definition shared by the execution list, the dashboard KPIs and the statistics [tech-decisions/TD-093].
 *
 * Technical dimensions are exact; label, tag path, worker prefix and error text are potentially expensive and
 * require a time window starting at a known point (see isExpensive()). Every value is validated on construction; an
 * invalid value is rejected, never ignored.
 */
final readonly class ExecutionFilter
{
    public const int MAX_VALUES = 50;
    public const int MAX_TEXT = 200;
    public const int MAX_ID = 255;

    /** the URL parameters of the filter (fromQuery() refuses every other parameter) */
    /**
     * Longest window of a filter with an expensive part (label contains, tag path, worker prefix, error text, exact
     * worker id without an index): seven times 24 hours of actual duration. A longer or open window is refused, never
     * shortened; a calendar week across a daylight saving change (169 hours) is longer.
     */
    public const int EXPENSIVE_MAX_SECONDS = 7 * 86400;

    public const array PARAMETERS = ['from', 'until', 'period', 'outcome', 'class', 'transport', 'tag', 'label', 'error_class', 'error', 'trace', 'correlation', 'message', 'worker', 'worker_id', 'min_run', 'min_attempt', 'bus', 'mode', 'version', 'run', 'schedule', 'task', 'skip_reason'];

    /** URL value of "without transport" (synchronous executions); internally the empty string */
    public const string NO_TRANSPORT = '-';

    /**
     * @param list<string> $outcomes       values of Outcome
     * @param list<string> $messageClasses exact
     * @param list<string> $transports     exact; '' is a synchronous execution without transport
     */
    public function __construct(
        public Period $period,
        public array $outcomes = [],
        public array $messageClasses = [],
        public array $transports = [],
        public ?string $tag = null,
        public ?string $labelContains = null,
        public ?string $errorClass = null,
        public ?string $errorContains = null,
        public ?string $traceId = null,
        public ?string $correlationId = null,
        public ?string $messageId = null,
        public ?string $workerPrefix = null,
        public ?int $minRunMs = null,
        public ?int $minAttempt = null,
        public ?string $bus = null,
        public ?string $executionMode = null,
        public ?string $applicationVersion = null,
        public ?string $scheduleRunId = null,
        public ?string $scheduleName = null,
        public ?string $scheduleTaskId = null,
        public ?string $skipReason = null,
        public ?string $workerId = null,
    ) {
        self::values('outcome', $outcomes, static fn (string $v): bool => null !== Outcome::tryFrom($v));
        self::values('class', $messageClasses, static fn (string $v): bool => '' !== $v && \strlen($v) <= self::MAX_ID);
        self::values('transport', $transports, static fn (string $v): bool => \strlen($v) <= self::MAX_ID);
        if (null !== $tag && !Tags::isValid($tag, self::MAX_ID)) {
            throw new InvalidFilter('tag', 'invalid_tag');
        }
        foreach (['label' => $labelContains, 'error' => $errorContains, 'worker' => $workerPrefix] as $field => $text) {
            if (null !== $text && ('' === trim($text) || mb_strlen($text) > self::MAX_TEXT || !mb_check_encoding($text, 'UTF-8'))) {
                throw new InvalidFilter($field, 'invalid_text');
            }
        }
        foreach (['error_class' => $errorClass, 'correlation' => $correlationId, 'message' => $messageId, 'bus' => $bus, 'version' => $applicationVersion, 'schedule' => $scheduleName, 'task' => $scheduleTaskId, 'skip_reason' => $skipReason] as $field => $value) {
            if (null !== $value && ('' === $value || \strlen($value) > self::MAX_ID || 1 === preg_match('/[\x00-\x1F\x7F]/', $value))) {
                throw new InvalidFilter($field, 'invalid_value');
            }
        }
        foreach (['trace' => $traceId, 'run' => $scheduleRunId, 'worker_id' => $workerId] as $field => $uuid) {
            if (null !== $uuid && !Uuid::isValid($uuid)) {
                throw new InvalidFilter($field, 'invalid_uuid');
            }
        }
        if (null !== $minRunMs && $minRunMs < 0) {
            throw new InvalidFilter('min_run', 'negative');
        }
        if (null !== $minAttempt && $minAttempt < 1) {
            throw new InvalidFilter('min_attempt', 'below_one');
        }
        if (null !== $executionMode && null === ExecutionMode::tryFrom($executionMode)) {
            throw new InvalidFilter('mode', 'unknown_mode');
        }
        if (null !== $scheduleTaskId && null === $scheduleName) {
            throw new InvalidFilter('task', 'task_without_schedule');
        }
        if ($this->isExpensive() && null === $period->from) {
            throw new InvalidFilter('period', 'expensive_filter_needs_window');
        }
        if ($this->isExpensive() && null !== $period->from && ($period->until ?? new \DateTimeImmutable())->getTimestamp() - $period->from->getTimestamp() > self::EXPENSIVE_MAX_SECONDS) {
            throw new InvalidFilter('period', 'expensive_window_too_long');
        }
    }

    /**
     * Parses URL query values (the copyable filter of the backend and the same contract for direct callers).
     *
     * @param array<string, mixed> $query
     *
     * @throws InvalidFilter
     */
    public static function fromQuery(array $query, \DateTimeImmutable $now, \DateTimeZone $zone, string $defaultPeriod = '7d'): self
    {
        foreach (array_keys($query) as $key) {
            if (!\in_array($key, self::PARAMETERS, true)) {
                throw new InvalidFilter((string) $key, 'unknown_parameter'); // never silently ignored
            }
        }
        $from = self::time($query, 'from', $zone);
        $until = self::time($query, 'until', $zone);
        if (null !== $from || null !== $until) {
            $period = Period::custom($from, $until);
        } else {
            $name = self::scalar($query, 'period') ?? $defaultPeriod;
            $period = Period::preset($name, $now, $zone);
        }

        return new self(
            period: $period,
            outcomes: self::list($query, 'outcome'),
            messageClasses: self::list($query, 'class'),
            // an empty value is no filter (empty form fields); "-" asks for executions without transport
            transports: array_values(array_unique(array_map(static fn (string $t): string => self::NO_TRANSPORT === $t ? '' : $t, self::list($query, 'transport')))),
            tag: self::scalar($query, 'tag'),
            labelContains: self::scalar($query, 'label'),
            errorClass: self::scalar($query, 'error_class'),
            errorContains: self::scalar($query, 'error'),
            traceId: self::scalar($query, 'trace'),
            correlationId: self::scalar($query, 'correlation'),
            messageId: self::scalar($query, 'message'),
            workerPrefix: self::scalar($query, 'worker'),
            minRunMs: self::int($query, 'min_run'),
            minAttempt: self::int($query, 'min_attempt'),
            bus: self::scalar($query, 'bus'),
            executionMode: self::scalar($query, 'mode'),
            applicationVersion: self::scalar($query, 'version'),
            scheduleRunId: self::scalar($query, 'run'),
            scheduleName: self::scalar($query, 'schedule'),
            scheduleTaskId: self::scalar($query, 'task'),
            skipReason: self::scalar($query, 'skip_reason'),
            workerId: self::scalar($query, 'worker_id'),
        );
    }

    /**
     * The copyable URL form; only set values.
     *
     * @return array<string, string|list<string>>
     */
    public function toQuery(): array
    {
        $query = 'custom' === $this->period->name
            ? array_filter(['from' => $this->period->from?->format(\DATE_ATOM), 'until' => $this->period->until?->format(\DATE_ATOM)], static fn (?string $v): bool => null !== $v)
            : ['period' => $this->period->name];
        $values = [
            'outcome' => $this->outcomes, 'class' => $this->messageClasses, 'transport' => array_map(static fn (string $t): string => '' === $t ? self::NO_TRANSPORT : $t, $this->transports),
            'tag' => $this->tag, 'label' => $this->labelContains, 'error_class' => $this->errorClass, 'error' => $this->errorContains,
            'trace' => $this->traceId, 'correlation' => $this->correlationId, 'message' => $this->messageId, 'worker' => $this->workerPrefix,
            'min_run' => null === $this->minRunMs ? null : (string) $this->minRunMs, 'min_attempt' => null === $this->minAttempt ? null : (string) $this->minAttempt,
            'bus' => $this->bus, 'mode' => $this->executionMode, 'version' => $this->applicationVersion, 'run' => $this->scheduleRunId,
            'schedule' => $this->scheduleName, 'task' => $this->scheduleTaskId, 'skip_reason' => $this->skipReason, 'worker_id' => $this->workerId,
        ];
        foreach ($values as $key => $value) {
            if (null !== $value && [] !== $value) {
                $query[$key] = $value;
            }
        }

        return $query;
    }

    /**
     * Canonical identity of the filter (the keyset cursor and the statistics cache are bound to it). Relative windows
     * are identified by their name, explicit windows by their bounds.
     */
    public function hash(): string
    {
        $query = $this->toQuery();
        ksort($query);
        foreach ($query as $key => $value) {
            if (\is_array($value)) {
                sort($value);
                $query[$key] = $value;
            }
        }

        return hash('sha256', json_encode($query, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    /**
     * Label contains, tag path, worker prefix and error text: potentially expensive [tech-decisions/TD-092]; the exact
     * worker id as well (no index on the column).
     */
    public function isExpensive(): bool
    {
        return null !== $this->labelContains || null !== $this->tag || null !== $this->workerPrefix || null !== $this->errorContains || null !== $this->workerId;
    }

    public function withPeriod(Period $period): self
    {
        return new self($period, $this->outcomes, $this->messageClasses, $this->transports, $this->tag, $this->labelContains, $this->errorClass, $this->errorContains, $this->traceId, $this->correlationId, $this->messageId, $this->workerPrefix, $this->minRunMs, $this->minAttempt, $this->bus, $this->executionMode, $this->applicationVersion, $this->scheduleRunId, $this->scheduleName, $this->scheduleTaskId, $this->skipReason, $this->workerId);
    }

    /**
     * @param list<string>           $values
     * @param \Closure(string): bool $valid
     */
    private static function values(string $field, array $values, \Closure $valid): void
    {
        if (\count($values) > self::MAX_VALUES) {
            throw new InvalidFilter($field, 'too_many_values');
        }
        foreach ($values as $value) {
            if (!$valid($value)) {
                throw new InvalidFilter($field, 'invalid_value');
            }
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function scalar(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new InvalidFilter($key, 'not_a_single_value');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string>
     */
    private static function list(array $query, string $key, bool $allowEmpty = false): array
    {
        $value = $query[$key] ?? [];
        if (\is_string($value)) {
            $value = [$value];
        }
        if (!\is_array($value)) {
            throw new InvalidFilter($key, 'not_a_list');
        }
        $result = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                throw new InvalidFilter($key, 'not_a_list');
            }
            if ('' === $item && !$allowEmpty) {
                continue;
            }
            if (!\in_array($item, $result, true)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function int(array $query, string $key): ?int
    {
        $value = self::scalar($query, $key);
        if (null === $value) {
            return null;
        }
        if (1 !== preg_match('/^\d{1,12}$/D', $value)) {
            throw new InvalidFilter($key, 'not_an_integer');
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function time(array $query, string $key, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $value = self::scalar($query, $key);
        if (null === $value) {
            return null;
        }
        foreach ([\DATE_ATOM, 'Y-m-d\TH:i:s.vP', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            $time = \DateTimeImmutable::createFromFormat('!'.$format, $value, $zone);
            if (false !== $time && $time->format($format) === $value) {
                return $time;
            }
        }

        throw new InvalidFilter($key, 'invalid_time');
    }
}
