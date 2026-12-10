<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

/**
 * Which data a prune run may delete.
 */
enum PruneScope: string
{
    /** Executions and audit entries, each with its configured retention (prune without options). */
    case All = 'all';
    /** Only executions (--execution-only, and every run with an execution filter). */
    case Executions = 'executions';
    /** Only audit entries (--audit-only). */
    case Audit = 'audit';
}
