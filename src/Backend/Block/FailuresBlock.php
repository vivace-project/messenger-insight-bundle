<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Block;

/**
 * The latest failed or retrying executions.
 *
 * @internal
 */
final class FailuresBlock extends InsightBlock
{
    protected function section(): string
    {
        return 'failures';
    }
}
