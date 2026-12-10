<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;

/**
 * Exactly one completion category per delivery observed by the receiving process.
 * Operative native processing, not business executions: relays, inbox skips, untracked processing and failures before
 * the handler start are no journalized handler executions. A missing executor report without positive handler proof
 * is never a "failed before handler": it stays unclassified_*.
 */
final class DeliveryOutcome
{
    public const string HANDLED = 'handled';
    public const string RETRYING = 'retrying';
    public const string FAILED = 'failed';

    /** All counters of a worker snapshot; "received" = sum of the completion categories + active deliveries. */
    public const array COUNTERS = [
        'received',
        'not_handled',
        'relay_forwarded',
        'relay_failed',
        'inbox_skipped',
        'completed_without_handler',
        'failed_before_handler',
        'tracked_handled',
        'tracked_retrying',
        'tracked_failed',
        'untracked_handled',
        'untracked_retrying',
        'untracked_failed',
        'unclassified_handled',
        'unclassified_retrying',
        'unclassified_failed',
    ];

    /**
     * Completion categories (every counter except "received").
     *
     * @return list<string>
     */
    public static function categories(): array
    {
        return \array_slice(self::COUNTERS, 1);
    }

    /**
     * @param self::HANDLED|self::RETRYING|self::FAILED $outcome native outcome observed in the receiving process
     */
    public static function classify(Envelope $envelope, string $outcome): string
    {
        $received = $envelope->last(ReceivedStamp::class);
        $relay = $envelope->last(OutboxStamp::class);
        if (null !== $received && null !== $relay && $relay->getTransportName() !== $received->getTransportName()) {
            return self::HANDLED === $outcome ? 'relay_forwarded' : 'relay_failed'; // forwarding, no handler
        }
        $delivery = $envelope->last(DeliveryStamp::class)?->delivery;
        if (null === $delivery) {
            return 'untracked_'.$outcome; // no individual details
        }
        if ($delivery->handlerStarted || true === $delivery->execution?->handlerStarted) {
            return 'tracked_'.$outcome; // positive handler proof (report, handler event or HandlerFailedException)
        }
        if ($delivery->inboxDuplicate && self::HANDLED === $outcome) {
            return 'inbox_skipped'; // positive native inbox decision of exactly this delivery [tech-decisions/TD-028]
        }
        if ($delivery->reportMissing && !$delivery->noHandler) {
            return 'unclassified_'.$outcome; // no report, no positive proof either way [tech-decisions/TD-046]
        }

        return self::HANDLED === $outcome ? 'completed_without_handler' : 'failed_before_handler';
    }
}
