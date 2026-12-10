<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

/**
 * Local, simple circuit breaker of the journal writes: closed → open after $threshold
 * consecutive relevant failures, no inserts for $cooldown seconds, then half-open with exactly one controlled probe.
 * Every admitted probe ends with exactly one defined transition:
 *  - success(): the journal answered → closed;
 *  - failure(): relevant infrastructure failure → open again (new cooldown);
 *  - abandon(): the probe performed no journal operation (local data error, journal connection in a transaction,
 *    error not attributable to the journal) → open with the cooldown already elapsed, so the next record probes;
 *    abandon() is a no-op unless a probe is still undecided, so it can always be called in a finally block.
 * Affected records are not buffered. Process-local, no distributed breaker. Not reset by the native service reset
 * (worker lifetime state).
 *
 * @internal
 */
final class CircuitBreaker
{
    public const string CLOSED = 'closed';
    public const string OPEN = 'open';
    public const string HALF_OPEN = 'half_open';

    private string $state = self::CLOSED;
    private int $consecutiveFailures = 0;
    private ?int $openedAtNs = null;
    public int $opened = 0;
    public int $skipped = 0;
    public int $probes = 0;
    public int $probesAbandoned = 0;
    public int $recoveries = 0;
    /** @var \Closure(): int monotonic nanoseconds */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock monotonic nanoseconds, injectable for tests
     */
    public function __construct(
        private readonly bool $enabled = true,
        private readonly int $threshold = 3,
        private readonly int $cooldownSeconds = 30,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
    }

    public function allowsAttempt(): bool
    {
        if (!$this->enabled || self::CLOSED === $this->state) {
            return true;
        }
        if (self::OPEN === $this->state && ($this->clock)() - (int) $this->openedAtNs >= $this->cooldownSeconds * 1_000_000_000) {
            $this->state = self::HALF_OPEN; // exactly one probe, decided by success(), failure() or abandon()
            ++$this->probes;

            return true;
        }
        ++$this->skipped;

        return false;
    }

    public function success(): void
    {
        if (self::CLOSED !== $this->state) {
            ++$this->recoveries;
        }
        $this->state = self::CLOSED;
        $this->consecutiveFailures = 0;
        $this->openedAtNs = null;
    }

    public function failure(): void
    {
        if (!$this->enabled) {
            return;
        }
        ++$this->consecutiveFailures;
        if (self::HALF_OPEN === $this->state || $this->consecutiveFailures >= $this->threshold) {
            if (self::OPEN !== $this->state) {
                ++$this->opened;
            }
            $this->state = self::OPEN;
            $this->openedAtNs = ($this->clock)();
        }
    }

    /**
     * The admitted attempt performed no journal operation: a still undecided half-open probe returns to open with the
     * original (elapsed) opening time, so the next record is the next probe. Closed and open states are unchanged.
     */
    public function abandon(): void
    {
        if (self::HALF_OPEN !== $this->state) {
            return;
        }
        $this->state = self::OPEN;
        ++$this->probesAbandoned;
    }

    public function state(): string
    {
        return $this->state;
    }

    public function consecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }
}
