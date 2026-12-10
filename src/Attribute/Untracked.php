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
 * Excludes a message class from individual tracking. With onlyWithoutHandler: true, the exclusion only
 * applies when the absence of a handler was positively determined by the native handler middleware; no own
 * handler resolution and no business processing are performed to decide it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Untracked
{
    public function __construct(
        public bool $onlyWithoutHandler = false,
    ) {
    }
}
