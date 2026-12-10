<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

/**
 * Insight identity of a dispatched logical message across its attempts: UUIDv7 and the observed dispatch
 * time in Unix milliseconds. Added by Insight at the first tracked dispatch, not by application code.
 */
final readonly class TraceStamp implements InsightStampInterface
{
    public function __construct(
        public string $traceId,
        public ?int $dispatchedAtMs,
    ) {
    }

    public function isValid(): bool
    {
        return null !== StampValues::uuid($this->traceId);
    }

    /**
     * The last valid TraceStamp of the envelope; invalid later stamps are ignored [tech-decisions/TD-079].
     */
    public static function lastValid(\Symfony\Component\Messenger\Envelope $envelope): ?self
    {
        foreach (array_reverse($envelope->all(self::class)) as $stamp) {
            if ($stamp instanceof self && $stamp->isValid()) {
                return $stamp;
            }
        }

        return null;
    }

    /**
     * @return array{v: int, trace_id: string, dispatched_at_ms: ?int}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'trace_id' => $this->traceId, 'dispatched_at_ms' => $this->dispatchedAtMs];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->traceId = StampValues::uuid($data['trace_id'] ?? null) ?? '';
        $this->dispatchedAtMs = StampValues::unixMs($data['dispatched_at_ms'] ?? null);
    }
}
