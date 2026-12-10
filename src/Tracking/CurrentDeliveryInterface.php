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
 * The worker delivery that is being processed in this process (innermost claimed frame). Internal seam of the inbox
 * observation; implemented by the ContextStore.
 *
 * @internal
 */
interface CurrentDeliveryInterface
{
    public function currentDelivery(): ?DeliveryContext;
}
