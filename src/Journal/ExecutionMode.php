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
 * Stored execution mode: worker processing (async) or synchronous processing (direct bus and sync://).
 */
enum ExecutionMode: string
{
    case Async = 'async';
    case Sync = 'sync';
}
