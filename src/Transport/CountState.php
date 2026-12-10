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
 * State of a native message count: only "ok" carries a number; the other states are never
 * shown as 0 and never summed.
 */
enum CountState: string
{
    case Ok = 'ok';
    case Unsupported = 'unsupported';
    case NotApplicable = 'not_applicable';
    case Unavailable = 'unavailable';
    case Unknown = 'unknown';
}
