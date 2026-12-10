<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

/**
 * The pause of a scope was changed concurrently between reading its generation and the conditional update; nothing
 * was written.
 */
final class ConcurrentPauseChange extends \RuntimeException
{
}
