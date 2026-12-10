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
 * Tags of a message class. Merged with dispatch, resolver and integration tags, validated and deduplicated.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Tags
{
    /** @var list<string> */
    public array $tags;

    public function __construct(string ...$tags)
    {
        $this->tags = array_values($tags);
    }
}
