<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Privacy;

/**
 * Fail-closed wrapper around the application redactor: a failing redactor never leads to unfiltered output; the
 * affected data is omitted. Counts failures for the diagnostics.
 *
 * @internal
 */
final class Redaction
{
    public int $failures = 0;

    public function __construct(
        private readonly DataRedactorInterface $redactor,
    ) {
    }

    /**
     * @return array{0: bool, 1: mixed} [success, redacted data]
     */
    public function redact(mixed $data, CaptureContext $context): array
    {
        try {
            return [true, $this->redactor->redact($data, $context)];
        } catch (\Throwable) {
            ++$this->failures;

            return [false, null];
        }
    }
}
