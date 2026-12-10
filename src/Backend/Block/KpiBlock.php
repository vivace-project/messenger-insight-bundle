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
 * The key figures of the last 24 hours.
 *
 * @internal
 */
final class KpiBlock extends InsightBlock
{
    protected function section(): string
    {
        return 'kpis';
    }
}
