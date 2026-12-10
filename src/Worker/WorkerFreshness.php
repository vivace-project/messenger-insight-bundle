<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

/**
 * Freshness of a worker entry, classified when reading from the age of the last observation. Stale is
 * no death diagnosis: native heartbeat gaps (blocking handler, full slots, stop drain) and crashes are not reliably
 * distinguishable; an entry disappears with its TTL, never as "dead".
 */
enum WorkerFreshness: string
{
    case Fresh = 'fresh';
    case Stale = 'stale';
    case Unknown = 'unknown';
}
