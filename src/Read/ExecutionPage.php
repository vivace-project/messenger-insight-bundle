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
 * One keyset page: no total count, no offset [tech-decisions/TD-090]. Cursors point to the older (next) and newer
 * (previous) neighbor pages; null when no such page exists. No snapshot consistency: rows written or deleted in the
 * meantime appear or disappear according to the keyset position.
 */
final readonly class ExecutionPage
{
    /**
     * @param list<ExecutionListItem> $items newest first
     */
    public function __construct(
        public array $items,
        public int $limit,
        public ?string $nextCursor,
        public ?string $previousCursor,
        public bool $cursorRejected = false,
    ) {
    }
}
