<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

/**
 * Result of the tracking and capture priorities for one envelope.
 *
 * @internal
 */
final readonly class TrackingDecision
{
    public function __construct(
        public bool $tracked,
        public bool $capturePayload,
        public bool $captureHandlerResults,
        public bool $onlyWithoutHandler,
    ) {
    }

    public static function untracked(): self
    {
        return new self(false, false, false, false);
    }
}
