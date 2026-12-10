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
 * Business message of the test schedules. "child" dispatches a follow-up message from the handler.
 */
final readonly class ScheduledMessage
{
    public function __construct(
        public string $id,
        public bool $fail = false,
    ) {
    }
}
