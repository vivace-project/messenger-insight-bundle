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
 * A cached read result with the time it was computed. "fresh" within its TTL; "stale" is the last valid result with its
 * original computed_at (never shown as current); "unavailable" when neither a result nor a coordinated computation was
 * possible (never an implicit zero) [tech-decisions/TD-095].
 *
 * @template-covariant T
 */
final readonly class Snapshot
{
    public const string FRESH = 'fresh';
    public const string STALE = 'stale';
    public const string UNAVAILABLE = 'unavailable';

    /**
     * @param T|null $value
     */
    public function __construct(
        public string $state,
        public mixed $value,
        public ?\DateTimeImmutable $computedAt,
        public bool $computedNow = false,
        public ?string $reason = null,
    ) {
    }

    /**
     * A snapshot without a value (unavailable, or a state carried over without data).
     *
     * @return self<never>
     */
    public static function empty(string $state, ?\DateTimeImmutable $computedAt = null, bool $computedNow = false, ?string $reason = null): self
    {
        return new self($state, null, $computedAt, $computedNow, $reason);
    }

    public function isAvailable(): bool
    {
        return self::UNAVAILABLE !== $this->state;
    }
}
