<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

use Vivace\MessengerInsightBundle\Action\ActionStatus;

/**
 * Result of a written export. Success means the file was completely produced, not that the client received it
 * completely. Failed: the export was aborted (client gone, read or write error) after $rows rows. $auditStatus is
 * "pending" when the audit completion could not be stored; nothing is repeated automatically.
 */
final readonly class ExportResult
{
    public function __construct(
        public ActionStatus $status,
        public string $reason,
        public int $rows,
        public bool $limited,
        public string $actionId,
        public string $auditStatus,
    ) {
    }
}
