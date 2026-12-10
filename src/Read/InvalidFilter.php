<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

/**
 * A filter value that is rejected, never silently ignored: the field and a stable reason code (no user input in the
 * message).
 */
final class InvalidFilter extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $field,
        public readonly string $reason,
    ) {
        parent::__construct(\sprintf('Invalid filter "%s": %s.', $field, $reason));
    }
}
