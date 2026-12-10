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
 * Excludes this dispatch from individual tracking; see Untracked for onlyWithoutHandler.
 */
final readonly class UntrackedStamp implements InsightStampInterface
{
    public function __construct(
        public bool $onlyWithoutHandler = false,
    ) {
    }

    /**
     * @return array{v: int, only_without_handler: bool}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'only_without_handler' => $this->onlyWithoutHandler];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->onlyWithoutHandler = StampValues::bool($data['only_without_handler'] ?? null, false);
    }
}
