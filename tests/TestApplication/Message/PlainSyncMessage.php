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
 * Not routed, no opt-in: synchronous tracking is off by default.
 */
final readonly class PlainSyncMessage
{
    public function __construct(public string $id)
    {
    }
}
