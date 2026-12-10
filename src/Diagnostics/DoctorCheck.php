<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Diagnostics;

/**
 * One doctor check: area, stable id, state, an English message and bounded technical details (no DSN, no credential,
 * no exception text, no message data).
 *
 * @internal the doctor is a command; its JSON output is the contract
 */
final readonly class DoctorCheck
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public string $area,
        public string $id,
        public CheckStatus $status,
        public string $message,
        public array $details = [],
    ) {
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function of(string $id, CheckStatus $status, string $message, array $details = []): self
    {
        return new self(explode('.', $id, 2)[0], $id, $status, $message, $details);
    }
}
