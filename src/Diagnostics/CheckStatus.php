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
 * State of one doctor check: PASS (verified), WARN (works with a limit or could only partly be verified), FAIL (not
 * usable as configured), SKIP (an optional integration is not installed or not active).
 *
 * @internal the doctor is a command; its JSON output is the contract
 */
enum CheckStatus: string
{
    case Pass = 'pass';
    case Warn = 'warn';
    case Fail = 'fail';
    case Skip = 'skip';
}
