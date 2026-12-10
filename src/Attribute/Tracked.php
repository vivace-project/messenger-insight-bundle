<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Attribute;

/**
 * Forces tracking of a message class. With sync: true, synchronous processing is tracked as well.
 * A TraceStamp alone is no opt-in.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Tracked
{
    public function __construct(
        public bool $sync = false,
    ) {
    }
}
