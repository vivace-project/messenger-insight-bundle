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
 * One capability of one transport: supported, not supported by the actual receiver object,
 * not applicable (e.g. sync://), disabled by Insight because a safety condition cannot be met or no opt-in exists
 *, or temporarily unavailable. A role can never enable a disabled capability.
 */
final readonly class Capability
{
    public const string SUPPORTED = 'supported';
    public const string UNSUPPORTED = 'unsupported';
    public const string NOT_APPLICABLE = 'not_applicable';
    public const string DISABLED = 'disabled';
    public const string UNAVAILABLE = 'unavailable';

    private function __construct(
        public string $state,
        public ?string $reason,
    ) {
    }

    public static function supported(): self
    {
        return new self(self::SUPPORTED, null);
    }

    public static function unsupported(string $reason): self
    {
        return new self(self::UNSUPPORTED, $reason);
    }

    public static function notApplicable(string $reason): self
    {
        return new self(self::NOT_APPLICABLE, $reason);
    }

    public static function disabled(string $reason): self
    {
        return new self(self::DISABLED, $reason);
    }

    public static function unavailable(string $reason): self
    {
        return new self(self::UNAVAILABLE, $reason);
    }

    public function isSupported(): bool
    {
        return self::SUPPORTED === $this->state;
    }

    /**
     * The more restrictive of two capabilities (a further condition can only restrict).
     */
    public function and(self $condition): self
    {
        return $this->isSupported() ? $condition : $this;
    }
}
