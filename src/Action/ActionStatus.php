<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

/**
 * Typed outcome of an administrative action: the mutation result, separate
 * from the audit status.
 */
enum ActionStatus: string
{
    /** The mutation is confirmed. */
    case Success = 'success';
    /** Nothing was changed. */
    case Failed = 'failed';
    /** Part of the mutation happened (e.g. copy sent, original not removed). */
    case Partial = 'partial';
    /** The outcome is not confirmed (e.g. send unconfirmed, lock lost during the send). */
    case Unknown = 'unknown';
    /** The message was not found under the lock; nothing was changed. */
    case NotFound = 'not_found';
    /** Batch item that was not processed (limit, abort, time budget). */
    case NotProcessed = 'not_processed';

    public function auditStatus(): string
    {
        return match ($this) {
            self::Success => 'success',
            self::Partial => 'partial',
            self::Unknown => 'unknown',
            default => 'failed',
        };
    }

    public function ambiguous(): bool
    {
        return self::Partial === $this || self::Unknown === $this;
    }
}
