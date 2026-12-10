<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\View;

use Vivace\MessengerInsightBundle\Action\ActionResult;
use Vivace\MessengerInsightBundle\Action\BatchItem;
use Vivace\MessengerInsightBundle\Action\BatchResult;

/**
 * Plain data of an action result for the shared result template (stored as a flash between POST and the redirect).
 * The mutation result and the audit status stay separate; only reason codes, counts and a few allow-listed details
 * are shown, never the text of an exception.
 *
 * @internal
 */
final class ResultView
{
    public const string FLASH = 'vivace_messenger_insight_result';
    public const int MAX_ITEMS = 100;
    private const array DETAIL_KEYS = ['error_class', 'trace_id', 'sent', 'generated', 'resume_at', 'run_id', 'paused'];

    /**
     * @return array<string, mixed>
     */
    public static function action(string $operation, ?string $target, ActionResult $result): array
    {
        return [
            'operation' => $operation,
            'target' => $target,
            'batch' => false,
            'status' => $result->status->value,
            'reason' => $result->reason,
            'action_id' => $result->actionId,
            'audit_status' => $result->auditStatus,
            'duplicate_possible' => $result->duplicatePossible,
            'details' => self::details($result->details),
            'items' => [],
            'counts' => [],
            'requested' => 1,
            'deduplicated' => 0,
            'more_items' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function batch(string $operation, ?string $target, BatchResult $result): array
    {
        $items = array_map(static fn (BatchItem $item): array => [
            'id' => $item->id,
            'status' => $item->result->status->value,
            'reason' => $item->result->reason,
            'duplicate_possible' => $item->result->duplicatePossible,
        ], \array_slice($result->items, 0, self::MAX_ITEMS));

        return [
            'operation' => $operation,
            'target' => $target,
            'batch' => true,
            'status' => $result->status->value,
            'reason' => $result->reason,
            'action_id' => $result->actionId,
            'audit_status' => $result->auditStatus,
            'duplicate_possible' => array_any($result->items, static fn (BatchItem $item): bool => $item->result->duplicatePossible),
            'details' => [],
            'items' => $items,
            'counts' => $result->counts,
            'requested' => $result->requested,
            'deduplicated' => \count($result->deduplicated),
            'more_items' => max(0, \count($result->items) - self::MAX_ITEMS),
        ];
    }

    /**
     * @param array<array-key, mixed> $details
     *
     * @return array<string, scalar>
     */
    private static function details(array $details): array
    {
        $shown = [];
        foreach (self::DETAIL_KEYS as $key) {
            $value = $details[$key] ?? null;
            if (\is_scalar($value)) {
                $shown[$key] = \is_string($value) ? mb_substr($value, 0, 255) : $value;
            }
        }

        return $shown;
    }
}
