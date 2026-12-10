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
 * A keyset cursor that is malformed, manipulated or bound to another filter or sort order. The list starts again
 * at its first page and says so.
 */
final class InvalidCursor extends \InvalidArgumentException
{
}
