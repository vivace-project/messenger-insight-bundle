<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

/**
 * Explicit tags of a dispatch (preferred tag source). Validated, redacted and limited when captured.
 */
final readonly class TagsStamp implements InsightStampInterface
{
    /** @var list<string> */
    public array $tags;

    public function __construct(string ...$tags)
    {
        $this->tags = array_values($tags);
    }

    /**
     * @return array{v: int, tags: list<string>}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'tags' => $this->tags];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->tags = StampValues::strings($data['tags'] ?? null);
    }
}
