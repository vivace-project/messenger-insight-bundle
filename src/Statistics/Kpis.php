<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

/**
 * Key figures of the journal for a filter: handled H, failed F (no further automatic retry), retrying R
 * (no proof of a pending retry), skipped S. Processing attempts N = H + F + R; observed executions N + S. Rates are
 * null with a denominator of 0 (unknown, not 0 %). Inbox skips are neither attempts nor part of the rates or the
 * time measurements [tech-decisions/TD-093].
 */
final readonly class Kpis
{
    public function __construct(
        public int $handled,
        public int $failed,
        public int $retrying,
        public int $skipped,
        public ?float $throughputPerMinute,
        public Measure $wait,
        public Measure $queueLatency,
        public Measure $run,
        public Measure $memory,
    ) {
    }

    public function attempts(): int
    {
        return $this->handled + $this->failed + $this->retrying;
    }

    public function executions(): int
    {
        return $this->attempts() + $this->skipped;
    }

    /** F / (H + F): completion failure rate, no logical message success rate. */
    public function completionFailureRate(): ?float
    {
        return self::ratio($this->failed, $this->handled + $this->failed);
    }

    /** (F + R) / N */
    public function attemptFailureRate(): ?float
    {
        return self::ratio($this->failed + $this->retrying, $this->attempts());
    }

    /** R / N */
    public function retryRate(): ?float
    {
        return self::ratio($this->retrying, $this->attempts());
    }

    /** H / N */
    public function attemptSuccessRate(): ?float
    {
        return self::ratio($this->handled, $this->attempts());
    }

    /**
     * Plain data for the shared snapshot cache (no objects in the cache).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'h' => $this->handled, 'f' => $this->failed, 'r' => $this->retrying, 's' => $this->skipped, 't' => $this->throughputPerMinute,
            'wait' => $this->wait->toArray(), 'latency' => $this->queueLatency->toArray(), 'run' => $this->run->toArray(), 'memory' => $this->memory->toArray(),
        ];
    }

    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data) || !\is_int($data['h'] ?? null) || !\is_int($data['f'] ?? null) || !\is_int($data['r'] ?? null) || !\is_int($data['s'] ?? null)) {
            throw new \UnexpectedValueException('Invalid key figure snapshot.');
        }
        $t = $data['t'] ?? null;

        return new self($data['h'], $data['f'], $data['r'], $data['s'], \is_int($t) || \is_float($t) ? (float) $t : null, Measure::fromArray($data['wait'] ?? null), Measure::fromArray($data['latency'] ?? null), Measure::fromArray($data['run'] ?? null), Measure::fromArray($data['memory'] ?? null));
    }

    private static function ratio(int $numerator, int $denominator): ?float
    {
        return 0 === $denominator ? null : $numerator / $denominator;
    }
}
