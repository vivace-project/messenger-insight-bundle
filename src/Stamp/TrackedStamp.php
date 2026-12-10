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
 * Forces tracking of this dispatch; sync: true also tracks synchronous processing.
 */
final readonly class TrackedStamp implements InsightStampInterface
{
    public function __construct(
        public bool $sync = false,
    ) {
    }

    /**
     * @return array{v: int, sync: bool}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'sync' => $this->sync];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->sync = StampValues::bool($data['sync'] ?? null, false);
    }
}
