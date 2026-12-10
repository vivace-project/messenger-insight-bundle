<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

use Vivace\MessengerInsightBundle\Attribute\Tracked;

/**
 * Persistence boundary probes (payload and handler result with arbitrary data, optional long failure).
 */
#[Tracked(sync: true)]
final readonly class BoundaryMessage
{
    /**
     * @param array<mixed> $data
     */
    public function __construct(
        public array $data = [],
        public ?string $failure = null,
    ) {
    }
}
