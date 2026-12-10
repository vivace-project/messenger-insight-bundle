<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

/**
 * Message of the administrative action tests; no routing in the base configuration (each test routes it).
 */
final readonly class ActionMessage
{
    public function __construct(
        public string $id,
        public bool $fail = false,
    ) {
    }
}
