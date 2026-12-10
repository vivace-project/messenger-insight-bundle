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
 * Default implementation: returns the data unchanged. Not an anonymization.
 */
final class NullDataRedactor implements DataRedactorInterface
{
    public function redact(mixed $data, CaptureContext $context): mixed
    {
        return $data;
    }
}
