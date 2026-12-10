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
 * Native count of one transport with its state and semantics: "messages in the transport" per transport
 * kind - not guaranteed waiting or immediately deliverable (Doctrine counts only currently available messages, Redis
 * the consumer group lag, AMQP the ready messages reported by the broker). Successful counts are cached 10 s, failures
 * 5 s; $stale marks a value served from that cache.
 */
final readonly class CountResult
{
    public function __construct(
        public string $transport,
        public CountState $state,
        public ?int $count,
        public ?string $semantics,
        public ?int $checkedAtMs,
        public bool $stale = false,
        public ?string $reason = null,
    ) {
    }

    /**
     * @return array{transport: string, state: string, count: ?int, semantics: ?string, checked_at_ms: ?int, reason: ?string}
     */
    public function toArray(): array
    {
        return ['transport' => $this->transport, 'state' => $this->state->value, 'count' => $this->count, 'semantics' => $this->semantics, 'checked_at_ms' => $this->checkedAtMs, 'reason' => $this->reason];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, bool $stale): ?self
    {
        $state = \is_string($data['state'] ?? null) ? CountState::tryFrom($data['state']) : null;
        if (null === $state || !\is_string($data['transport'] ?? null)) {
            return null;
        }
        $count = \is_int($data['count'] ?? null) && CountState::Ok === $state ? $data['count'] : null;

        return new self($data['transport'], $state, $count, \is_string($data['semantics'] ?? null) ? $data['semantics'] : null, \is_int($data['checked_at_ms'] ?? null) ? $data['checked_at_ms'] : null, $stale, \is_string($data['reason'] ?? null) ? $data['reason'] : null);
    }
}
