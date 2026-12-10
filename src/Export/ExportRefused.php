<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

/**
 * An export that is not started: nothing was written and, except for nothing, no audit entry exists. Reasons:
 * empty (no matching row), limit_exceeded (more rows than the limit of the format; an explicitly confirmed limited
 * export is possible), format_not_supported, audit_not_durable and audit_unavailable (no export without a durable
 * initial audit entry).
 */
final class ExportRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $limit = 0,
    ) {
        parent::__construct('The export was not started: '.$reason.'.');
    }
}
