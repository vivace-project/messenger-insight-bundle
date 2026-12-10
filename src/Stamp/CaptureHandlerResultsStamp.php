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
 * Capture of handler results for this dispatch: true = opt-in, false = explicit exclusion that wins regardless of its source
 *.
 */
final readonly class CaptureHandlerResultsStamp implements InsightStampInterface
{
    public function __construct(
        public bool $enabled = true,
    ) {
    }

    /**
     * @return array{v: int, enabled: bool}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'enabled' => $this->enabled];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->enabled = StampValues::bool($data['enabled'] ?? null, false); // privacy by default: no valid value, no opt-in
    }
}
