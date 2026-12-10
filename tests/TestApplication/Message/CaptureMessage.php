<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

use Vivace\MessengerInsightBundle\Attribute\CaptureHandlerResults;
use Vivace\MessengerInsightBundle\Attribute\CapturePayload;
use Vivace\MessengerInsightBundle\Attribute\Label;
use Vivace\MessengerInsightBundle\Attribute\Tags;

/**
 * Routed to "async"; payload and result capture opt-in, label and tags by attribute.
 */
#[CapturePayload]
#[CaptureHandlerResults]
#[Label('Order {id}')]
#[Tags('order', 'order:export')]
final readonly class CaptureMessage
{
    /**
     * @param array<mixed> $data
     */
    public function __construct(
        public string $id,
        public string $secret = '',
        public array $data = [],
        public bool $fail = false,
    ) {
    }
}
