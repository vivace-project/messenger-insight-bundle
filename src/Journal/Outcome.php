<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

/**
 * Processing outcome of a journalized execution. No persistent running/unknown/partial outcomes.
 */
enum Outcome: string
{
    /** Successfully observed Messenger processing incl. the transaction outcome; no promise about all side effects. */
    case Handled = 'handled';
    /** Failed, and Symfony planned another automatic retry (not a guarantee that the retry was forwarded). */
    case Retrying = 'retrying';
    /** Failed without another automatic retry (not a guarantee for an existing failure message). */
    case Failed = 'failed';
    /** Positively detected inbox skip, no business attempt. */
    case Skipped = 'skipped';
}
