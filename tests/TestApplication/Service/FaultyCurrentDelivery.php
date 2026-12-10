<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Vivace\MessengerInsightBundle\Tracking\CurrentDeliveryInterface;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;

/**
 * I5: injected failure of the delivery lookup of the inbox observation.
 */
final class FaultyCurrentDelivery implements CurrentDeliveryInterface
{
    public function currentDelivery(): ?DeliveryContext
    {
        throw new \RuntimeException('injected failure of the Insight delivery lookup (I5)');
    }
}
