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
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;

/**
 * How the current bus dispatch processes the envelope.
 *
 * @internal
 */
enum DispatchKind
{
    /** Received and processed by a worker (messenger:consume, messenger:failed:retry). */
    case Worker;
    /** Direct synchronous bus processing without transport. */
    case DirectSync;
    /** Processed by the sync:// transport inside dispatch(); stored as "sync" with the transport name. */
    case SyncTransport;

    public static function of(Envelope $envelope): self
    {
        if (null !== $envelope->last(ConsumedByWorkerStamp::class)) {
            return self::Worker;
        }

        return null !== $envelope->last(ReceivedStamp::class) ? self::SyncTransport : self::DirectSync;
    }

    public function mode(): ExecutionMode
    {
        return self::Worker === $this ? ExecutionMode::Async : ExecutionMode::Sync;
    }
}
