<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

/**
 * A prune option that is rejected before the first DELETE, never silently ignored: the option and a stable reason
 * code (no user input in the message).
 */
final class InvalidPruneRequest extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $option,
        public readonly string $reason,
    ) {
        parent::__construct(\sprintf('Invalid prune option "%s": %s.', $option, $reason));
    }
}
