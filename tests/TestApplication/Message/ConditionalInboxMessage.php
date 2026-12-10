<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

use Vivace\MessengerInsightBundle\Attribute\Untracked;

/**
 * Inbox combinations: #[Untracked(onlyWithoutHandler: true)] on an inbox transport.
 */
#[Untracked(onlyWithoutHandler: true)]
final readonly class ConditionalInboxMessage
{
    public function __construct(public string $id)
    {
    }
}
