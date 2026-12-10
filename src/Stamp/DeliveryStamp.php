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
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;

/**
 * Local, NonSendable carrier of the worker delivery context. Never transported, no public API.
 *
 * @internal
 */
final readonly class DeliveryStamp implements NonSendableStampInterface, InsightStampInterface
{
    public function __construct(
        public DeliveryContext $delivery,
    ) {
    }
}
