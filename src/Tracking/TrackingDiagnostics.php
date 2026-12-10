<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

/**
 * Operational counters of this process for diagnosis and the worker snapshot. Not
 * persisted, not part of the journal statistics. Not reset by the native service reset.
 *
 * @internal
 */
final class TrackingDiagnostics
{
    public int $deliveries = 0;
    public int $executionsFinished = 0;
    public int $executionsPersisted = 0;
    public int $reducedExecutions = 0;
    public int $unclassifiedHandled = 0;
    public int $unclassifiedRetrying = 0;
    public int $unclassifiedFailed = 0;
    public int $noHandlerDeliveries = 0;
    public int $recordBuildFailures = 0;
    public int $eventListenerFailures = 0;
    public int $reportsTooLarge = 0;
    /** Native message/correlation/causation ids longer than their column: stored as null, never truncated. */
    public int $identifiersNotRepresentable = 0;
    /** Names (message class, bus, transport, worker, application version, error class) cut to their column length. */
    public int $namesTruncated = 0;
    /** Inbox skip records built (positive native inbox decision). */
    public int $inboxSkips = 0;

    public function unclassified(string $outcome): void
    {
        match ($outcome) {
            'handled' => ++$this->unclassifiedHandled,
            'retrying' => ++$this->unclassifiedRetrying,
            default => ++$this->unclassifiedFailed,
        };
    }
}
