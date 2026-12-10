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
 * Rights of a read request, set by trusted application code (the backend from the authenticated user's roles), never
 * from request values. Stored payloads need the explicit payload right in addition to the right to see the
 * execution; errors, stack frames and handler details need only the base right.
 */
final readonly class ReadAccess
{
    private function __construct(
        public bool $payload,
    ) {
    }

    public static function withoutPayload(): self
    {
        return new self(false);
    }

    public static function withPayload(): self
    {
        return new self(true);
    }
}
