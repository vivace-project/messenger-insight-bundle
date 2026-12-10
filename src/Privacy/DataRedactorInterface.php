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
 * Binding extension point for the application's privacy decisions. Called before normalization,
 * journal persistence and publication in the report channel. Exception data is passed as an array with the keys
 * class, message, code, file, line and trace (frames without arguments); labels as string, tags as list of strings.
 * Return the redacted data; throwing makes Insight omit the affected data (never stored unfiltered).
 */
interface DataRedactorInterface
{
    public function redact(mixed $data, CaptureContext $context): mixed;
}
