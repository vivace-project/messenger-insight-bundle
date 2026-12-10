<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;

/**
 * Phase of each concrete scheduled delivery, bound to its message object.
 *
 * The native PreRunEvent carries no receiver name. It is dispatched in the original scheduler step and again when a
 * redispatched copy (which keeps its ScheduledStamp) is consumed by the target consumer. Only the original step may
 * be paused: a cancel in the target consumer would reject an already sent message [tech-decisions/TD-066].
 * The phase is set for every received scheduled envelope before the native listener runs, and looked up by the
 * message object of the PreRunEvent; no entry means an unknown phase and never a cancel.
 *
 * @internal
 */
final class DeliveryPhases
{
    /** @var \WeakMap<object, array{original: bool, run: ?ScheduleRunStamp}> */
    private \WeakMap $phases;

    public function __construct()
    {
        $this->phases = new \WeakMap();
    }

    public function bind(object $message, bool $original, ?ScheduleRunStamp $run): void
    {
        $this->phases[$message] = ['original' => $original, 'run' => $run];
    }

    /**
     * The run of the original scheduler step of this message, or null when the phase is not the positively
     * identified original step (also when it is unknown).
     */
    public function originalRun(object $message): ?ScheduleRunStamp
    {
        $phase = $this->phases[$message] ?? null;

        return null !== $phase && $phase['original'] ? $phase['run'] : null;
    }

    public function release(object $message): void
    {
        unset($this->phases[$message]);
    }
}
