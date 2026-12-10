<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Local, NonSendable key of one delivery observed by the WorkerMonitor in the receiving process (every delivery;
 * tracked or not). Never transported, no public API.
 *
 * @internal
 */
final readonly class WorkerDeliveryStamp implements NonSendableStampInterface, InsightStampInterface
{
    public function __construct(
        public string $key,
    ) {
    }
}
