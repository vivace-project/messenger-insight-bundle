<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Marker of every Messenger Insight stamp [tech-decisions/TD-076]. Used by the transport stamp policy (strict "none")
 * and by
 * defensive decoding. No Insight stamp implements PropagatedStampInterface: nothing is inherited by follow-up messages.
 */
interface InsightStampInterface extends StampInterface
{
}
