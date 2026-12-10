<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

/**
 * One message of a transport listing or detail: only metadata from known stamps, unknown stamps with their
 * class name only, no payload. A message that cannot be decoded keeps $messageClass null (no invented class) and is
 * not retryable.
 */
final readonly class MessageSummary
{
    /**
     * @param list<string> $stamps class names of all stamps (unknown stamps: class name only)
     */
    public function __construct(
        public string $id,
        public bool $decodable,
        public ?string $messageClass,
        public ?string $label,
        public ?string $traceId,
        public ?int $attempt,
        public ?int $redeliveryCount,
        public ?int $queuedAtMs,
        public ?int $delayMs,
        public ?string $originalTransport,
        public ?string $errorClass,
        public ?string $errorMessage,
        public ?int $failedAtMs,
        public bool $manualRetry,
        public array $stamps,
    ) {
    }
}
