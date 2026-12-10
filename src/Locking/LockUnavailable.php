<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Locking;

/**
 * The lock store failed or is not configured: no protected operation may run.
 *
 * @internal
 */
final class LockUnavailable extends \RuntimeException
{
}
