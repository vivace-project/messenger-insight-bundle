<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\View;

use Vivace\MessengerInsightBundle\Export\ExportRefused;

/**
 * A refused export for the shared result alert (one sentence, no audit entry exists).
 *
 * @internal
 */
final class ExportView
{
    public const string TOKEN = 'vivace_messenger_insight_export';

    /**
     * @return array<string, mixed>
     */
    public static function refused(string $reason): array
    {
        return [
            'operation' => 'export',
            'target' => null,
            'batch' => false,
            'status' => 'empty' === $reason ? 'not_found' : 'failed',
            'reason' => 'export_'.$reason,
            'action_id' => null,
            'audit_status' => null,
            'duplicate_possible' => false,
            'details' => [],
            'items' => [],
            'counts' => [],
            'requested' => 1,
            'deduplicated' => 0,
            'more_items' => 0,
        ];
    }

    public static function reason(ExportRefused $refused): string
    {
        return $refused->reason;
    }
}
