<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Event;

use Vivace\MessengerInsightBundle\Audit\ActionSource;

/**
 * Dispatched once per audited administrative operation (single action or batch) after its audit completion attempt,
 * with the result: status of the mutation, audit status (may stay "pending" when the final audit update failed) and
 * duplicate_possible. Not dispatched for refusals before the audit entry. Only filtered data.
 * Target fields: for message actions the transport and the message id; for scheduler actions (schedule_trigger,
 * schedule_pause, schedule_resume, batch_schedule_resume) the schedule name in $transport and the task id (null for
 * the schedule scope or a batch) in $messageId.
 * Listener exceptions are caught and logged; a confirmed action is never reclassified. Best effort.
 */
final readonly class AdministrativeActionCompletedEvent
{
    /**
     * @param array<string, int> $counts batch: status value => items; single action: empty
     */
    public function __construct(
        public string $actionId,
        public string $action,
        public string $transport,
        public ?string $messageId,
        public string $status,
        public string $reason,
        public string $auditStatus,
        public bool $duplicatePossible,
        public array $counts,
        public string $actorIdentifier,
        public ActionSource $source,
    ) {
    }
}
