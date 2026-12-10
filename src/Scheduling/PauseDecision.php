<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

/**
 * Pause decision for one scheduled message: whether it is suppressed, the most specific active scope and its observed
 * generation (paused_at), and the source of the decision (fresh, cache, last_known, initial_unknown).
 */
final readonly class PauseDecision
{
    public function __construct(
        public bool $paused,
        public ?string $scopeKey,
        public ?\DateTimeImmutable $pausedAt,
        public string $source,
    ) {
    }
}
