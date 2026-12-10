<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Inbox;

/**
 * Inbox observation status and counters for the later Doctor (the Doctor shows the actual availability of the inbox
 * skip detection). The status is decided at container compile time by the InboxObservationPass:
 *  - "not_configured": no native inbox in this application;
 *  - "active": every inbox of the native InboxMiddleware locator is observed;
 *  - "unsupported_structure": the internal locator wiring is unknown; nothing is wrapped, no skip detection, no skip
 *    record, no heuristic (controlled fallback);
 *  - "disabled": kill-switch, no tracking.
 *
 * @internal
 */
final class InboxDiagnostics
{
    public int $duplicatesObserved = 0;
    /** record() === false of a current delivery that did not match it (other id, consumer or running handler; no skip). */
    public int $unboundObservations = 0;
    /** record() === false without any current Insight delivery, e.g. an untracked message (no skip, no error). */
    public int $withoutDelivery = 0;
    /** The observation itself failed (the native result was still returned unchanged). */
    public int $observationFailures = 0;

    /**
     * @param list<string> $transports observed inbox transports
     */
    public function __construct(
        public readonly string $status = 'not_configured',
        public readonly array $transports = [],
    ) {
    }
}
