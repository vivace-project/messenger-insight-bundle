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
 * Label and tags imported from the optional interop headers x-insight-label / x-insight-tags of a transport that
 * accepts them. External observation data, not authenticated: the imported label is the
 * lowest label source, the imported tags are added after the local tags, reserved technical tags are never taken over
 * [tech-decisions/TD-110]. Created only by the Insight header mapper; never exported as a header itself.
 *
 * Stable transport contract: explicit versioned representation, unknown fields ignored, invalid values
 * dropped.
 */
final readonly class ImportedMetadataStamp implements InsightStampInterface
{
    /** @var list<string> */
    public array $tags;

    /**
     * @param list<string> $tags
     */
    public function __construct(
        public ?string $label = null,
        array $tags = [],
    ) {
        $this->tags = array_values($tags);
    }

    /**
     * @return array{v: int, label: ?string, tags: list<string>}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'label' => $this->label, 'tags' => $this->tags];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->label = StampValues::string($data['label'] ?? null);
        $this->tags = StampValues::strings($data['tags'] ?? null);
    }
}
