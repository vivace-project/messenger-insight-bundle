<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Metadata;

/**
 * Mailer label options (configuration "mailer").
 *
 * @internal
 */
final readonly class MailerOptions
{
    public function __construct(
        public bool $enabled = true,
        public bool $subjectInLabel = true,
        public bool $recipientInLabel = false,
        public bool $recipientCountInLabel = true,
    ) {
    }
}
