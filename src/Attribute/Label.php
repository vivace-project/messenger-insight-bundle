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
 * Label of a message class. Placeholders "{property}" are read with PropertyAccess; a failing
 * placeholder leaves the label unresolved (fail-open). A LabelStamp of the dispatch has priority.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Label
{
    public function __construct(
        public string $template,
    ) {
    }
}
