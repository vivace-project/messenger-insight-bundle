<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

/**
 * Reverse lookup journal → failure transports: hit count and search completeness separately.
 * $complete refers only to the range observable through the supported native listing APIs (at most 500 loaded messages
 * per failure transport); a non-listable or failing transport or a reached limit makes the result incomplete. "Not
 * found" is no proof of absence; $unique is one unique observed hit in that range. The lookup replaces neither the
 * authorization nor the lock nor the renewed find before a mutation.
 */
final readonly class FailureLookupResult
{
    /**
     * @param list<array{transport: string, id: string}>                                             $matches
     * @param array<string, array{state: string, loaded: int, limit_reached: bool, reason: ?string}> $transports
     */
    public function __construct(
        public string $traceId,
        public array $matches,
        public bool $complete,
        public array $transports,
    ) {
    }

    public function count(): int
    {
        return \count($this->matches);
    }

    public function unique(): bool
    {
        return 1 === \count($this->matches);
    }
}
