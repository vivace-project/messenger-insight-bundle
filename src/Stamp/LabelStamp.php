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
 * Explicit label of a dispatch (highest label source). Redacted and limited when it is captured.
 */
final readonly class LabelStamp implements InsightStampInterface
{
    public function __construct(
        public string $label,
    ) {
    }

    /**
     * @return array{v: int, label: string}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'label' => $this->label];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->label = StampValues::string($data['label'] ?? null) ?? '';
    }
}
