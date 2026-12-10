<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Privacy;

/**
 * Context of a capture passed to the redactor.
 */
final readonly class CaptureContext
{
    public function __construct(
        public CaptureType $type,
        public ?string $messageClass = null,
        public ?string $handlerClass = null,
        public ?string $transport = null,
        public ?string $bus = null,
    ) {
    }
}
