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
 * A nested envelope contains itself (only possible through manipulated deserialization): it is never followed endlessly
 * and never passed on unfiltered.
 *
 * @internal
 */
final class NestedEnvelopeCycleException extends \RuntimeException
{
}
