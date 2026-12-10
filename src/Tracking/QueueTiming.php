<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\StampValues;

/**
 * Queue timing in the receiving process: queued_at = last valid EnqueueStamp, available_at =
 * queued_at + effective delay, wait_ms = received - queued, queue_latency_ms = received - available. Negative,
 * contradictory or not reliably determinable values stay null, never 0. A message received from another transport
 * than its processing transport (e.g. native failure retry) has no target queue timing.
 *
 * @internal
 */
final class QueueTiming
{
    public static function apply(ExecutionContext $context, Envelope $envelope, int $receivedAtMs, string $receiver): void
    {
        $context->receivedAt = Time::fromMs($receivedAtMs);
        if ($receiver !== $envelope->last(ReceivedStamp::class)?->getTransportName()) {
            return;
        }
        $queued = null;
        foreach (array_reverse($envelope->all(EnqueueStamp::class)) as $stamp) {
            if ($stamp->isValid()) {
                $queued = $stamp->queuedAtMs;
                break;
            }
        }
        if (null === $queued) {
            return;
        }
        $delay = max(0, $envelope->last(DelayStamp::class)?->getDelay() ?? 0);
        $context->queuedAt = Time::fromMs($queued);
        $wait = $receivedAtMs - $queued;
        $context->waitMs = $wait >= 0 ? $wait : null;
        if ($delay > StampValues::MAX_MS - $queued) {
            return; // not representable availability (absurd delay): unknown instead of an integer overflow
        }
        $available = $queued + $delay;
        $context->availableAt = Time::fromMs($available);
        $latency = $receivedAtMs - $available;
        $context->queueLatencyMs = $latency >= 0 ? $latency : null;
    }
}
