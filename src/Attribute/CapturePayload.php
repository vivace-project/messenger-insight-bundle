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
 * Payload capture opt-in (true) or explicit exclusion (false) for a message class. An explicit false
 * wins regardless of its source. Mail payloads are never journalized.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class CapturePayload
{
    public function __construct(
        public bool $enabled = true,
    ) {
    }
}
