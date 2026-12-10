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
 * Dispatched once per completed prune run (not for a dry run and not for refusals before the audit entry), after the
 * audit completion attempt: confirmed deletions per outcome, deleted audit entries, batches, whether the run was
 * complete or ended by the time budget, and the audit status. No execution data. Listener exceptions are caught and
 * logged; they change neither the deletions nor the audit entry. Best effort.
 */
final readonly class JournalPrunedEvent
{
    /**
     * @param array<string, int> $executions deleted executions per outcome
     */
    public function __construct(
        public string $actionId,
        public string $status,
        public string $reason,
        public bool $complete,
        public array $executions,
        public int $audit,
        public int $batches,
        public int $durationMs,
        public string $auditStatus,
        public string $actorIdentifier,
        public ActionSource $source,
    ) {
    }
}
