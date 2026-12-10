<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Audit;

/**
 * Origin of an administrative action (column source). Backend, CLI and direct PHP calls use the same
 * action services and rules; the source is recorded, it grants nothing.
 */
enum ActionSource: string
{
    case Backend = 'backend';
    case Cli = 'cli';
    case Api = 'api';
}
