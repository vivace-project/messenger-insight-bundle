<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

/**
 * Thrown by the action guard middleware when an administrative dispatch would be handled in the administrative process
 * (no sender selected): no handler runs.
 *
 * @internal
 */
final class SynchronousHandlingRefused extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Messenger Insight refused the synchronous handling of an administrative dispatch.');
    }
}
