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
 * Marks exactly the processing step that an Insight retry action triggered manually.
 *
 * Created only by MessageActions after a successful audit-first preparation; it carries the attempt it applies to
 * (the next attempt after the last valid one of the stored envelope), the attempt it repeats and the audit action id.
 * The reserved tag retry:manual is derived from it only while the current attempt equals {@see $attempt}: following
 * automatic retries of the same envelope keep the stamp but are not marked [tech-decisions/TD-051]. It is no
 * authorization proof.
 * Transportable technical stamp: explicit serialized form, unknown fields ignored, never an interop header,
 * removed under the none policy.
 */
final readonly class ManualRetryStamp implements InsightStampInterface
{
    public function __construct(
        public string $actionId,
        public int $attempt,
        public ?int $retriedAttempt = null,
    ) {
    }

    public function isValid(): bool
    {
        return null !== StampValues::uuid($this->actionId) && null !== StampValues::attempt($this->attempt)
            && (null === $this->retriedAttempt || null !== StampValues::attempt($this->retriedAttempt));
    }

    /**
     * Whether this stamp marks the given (current) attempt.
     */
    public function marks(?int $attempt): bool
    {
        return null !== $attempt && $this->isValid() && $attempt === $this->attempt;
    }

    /**
     * @return array{v: int, action_id: string, attempt: int, retried_attempt: ?int}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'action_id' => $this->actionId, 'attempt' => $this->attempt, 'retried_attempt' => $this->retriedAttempt];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->actionId = StampValues::uuid($data['action_id'] ?? null) ?? '';
        $this->attempt = StampValues::attempt($data['attempt'] ?? null) ?? 0;
        $this->retriedAttempt = StampValues::attempt($data['retried_attempt'] ?? null);
    }
}
