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
 * Routed to "async". failTimes: the first n processings fail; failure: "handler" (HandlerFailedException) or
 * "after" (raw exception after the handlers, like a commit failure).
 */
final readonly class AsyncMessage
{
    public function __construct(
        public string $id,
        public int $failTimes = 0,
        public string $failure = 'handler',
        public bool $writeBusinessRow = false,
        public int $sleepMs = 0,
        public bool $dispatchChild = false,
    ) {
    }
}
