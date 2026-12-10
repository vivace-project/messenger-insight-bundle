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
 * Business processing attempt of a delivery branch. The handler envelope of a tracked execution
 * carries exactly one valid AttemptStamp; in transit stamps may accumulate and the last valid one is authoritative.
 */
final readonly class AttemptStamp implements InsightStampInterface
{
    public function __construct(
        public int $attempt,
    ) {
    }

    public function isValid(): bool
    {
        return null !== StampValues::attempt($this->attempt);
    }

    /**
     * @return array{v: int, attempt: int}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'attempt' => $this->attempt];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->attempt = StampValues::attempt($data['attempt'] ?? null) ?? 0; // 0 = invalid, ignored by the tracking
    }
}
