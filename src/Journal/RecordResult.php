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
 * @internal
 */
enum RecordResult
{
    /** Inserted by this call. */
    case Inserted;
    /** Ambiguous first attempt (connection lost), the repetition met the own row: persisted, verified. */
    case Verified;
    /** The same execution was already recorded before (no second row, no event). */
    case Duplicate;
    /** Not persisted (error, foreign id conflict, journal connection in a transaction). */
    case Dropped;
    /** Not attempted: the circuit breaker is open. */
    case BreakerOpen;

    public function persisted(): bool
    {
        return self::Inserted === $this || self::Verified === $this;
    }
}
