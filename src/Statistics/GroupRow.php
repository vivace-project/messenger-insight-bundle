<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

/**
 * One group of the statistics table: the key ('' for executions without a value, e.g. synchronous without transport or
 * without tags) and its key figures.
 */
final readonly class GroupRow
{
    public function __construct(
        public string $key,
        public Kpis $kpis,
    ) {
    }
}
