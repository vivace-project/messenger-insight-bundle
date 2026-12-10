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
 * The separately authorized detail of one execution. The stored payload is only contained with the payload right
 * (payloadState "hidden" otherwise); "not_captured" when no payload was stored. Handlers and error details need the
 * base right only.
 */
final readonly class ExecutionDetail
{
    public const string PAYLOAD_AVAILABLE = 'available';
    public const string PAYLOAD_HIDDEN = 'hidden';
    public const string PAYLOAD_NOT_CAPTURED = 'not_captured';

    /**
     * @param array<array-key, mixed>|null $errorDetails
     * @param list<mixed>                  $handlers
     * @param array<array-key, mixed>|null $payload
     */
    public function __construct(
        public ExecutionListItem $summary,
        public string $messageId,
        public string $correlationId,
        public string $causationId,
        public ?string $workerId,
        public ?\DateTimeImmutable $dispatchedAt,
        public ?\DateTimeImmutable $queuedAt,
        public ?\DateTimeImmutable $availableAt,
        public ?\DateTimeImmutable $receivedAt,
        public ?\DateTimeImmutable $startedAt,
        public ?int $redeliveryCount,
        public ?string $errorMessage,
        public ?array $errorDetails,
        public array $handlers,
        public string $payloadState,
        public ?array $payload,
        public string $scheduleName,
        public string $scheduleTaskId,
        public ?\DateTimeImmutable $scheduleTriggeredAt,
        public bool $scheduleManual,
    ) {
    }
}
