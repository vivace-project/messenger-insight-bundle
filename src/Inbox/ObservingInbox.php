<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Inbox;

use Symfony\Component\Messenger\Inbox\InboxInterface;
use Vivace\MessengerInsightBundle\Tracking\CurrentDeliveryInterface;

/**
 * Positive inbox duplicate observation: wraps a native inbox ONLY in the
 * locator of the native InboxMiddleware (InboxObservationPass). The decision, its persistence and the transaction stay
 * native: return values and exceptions are passed on unchanged, no additional database operation, no own
 * deduplication logic.
 *
 * Only InboxInterface::record() === false counts, and only when it belongs to the delivery that is being processed in
 * this process: the innermost claimed worker delivery, with the same native message id, an expected consumer and no
 * handler started yet. Anything else (no delivery, another message id or consumer, a nested dispatch) is no skip and is
 * counted as unbound. A failing observation never changes the native result (fail-open). The skip itself is recorded
 * only at the observed successful worker end (TrackingListener).
 *
 * @internal
 */
final class ObservingInbox implements InboxInterface
{
    public function __construct(
        private readonly InboxInterface $inner,
        private readonly CurrentDeliveryInterface $store,
        private readonly InboxDiagnostics $diagnostics,
    ) {
    }

    public function record(string $consumer, string $messageId): bool
    {
        $recorded = $this->inner->record($consumer, $messageId);
        if ($recorded) {
            return true;
        }
        try {
            $delivery = $this->store->currentDelivery();
            if (null === $delivery) {
                ++$this->diagnostics->withoutDelivery; // untracked deliveries carry no context
            } elseif (!$delivery->handlerStarted && !$delivery->inboxDuplicate
                && $delivery->messageId === $messageId && \in_array($consumer, $delivery->inboxConsumers, true)) {
                $delivery->inboxDuplicate = true;
                ++$this->diagnostics->duplicatesObserved;
            } else {
                ++$this->diagnostics->unboundObservations;
            }
        } catch (\Throwable) {
            ++$this->diagnostics->observationFailures;
        }

        return false;
    }

    public function forget(string $consumer, string $messageId): void
    {
        $this->inner->forget($consumer, $messageId);
    }
}
