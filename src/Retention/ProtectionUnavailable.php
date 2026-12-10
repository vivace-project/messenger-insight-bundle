<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

/**
 * The keep-per-task protection or the orphan classification cannot be determined reliably: nothing is deleted.
 *
 * @internal
 */
final class ProtectionUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The prune protection cannot be determined: '.$reason.'.');
    }
}
