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
 * Activity of the last written snapshot: busy = observed active deliveries, not necessarily running
 * handlers (natively held back deliveries under process concurrency count as active too).
 */
enum WorkerActivity: string
{
    case Idle = 'idle';
    case Busy = 'busy';
}
