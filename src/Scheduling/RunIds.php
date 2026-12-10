<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;

/**
 * Run ids of observed native triggerings and the registry of run stamps issued by Insight or received from a transport
 * in this process.
 *
 * The native MessageGenerator passes the same MessageContext object to every message of one triggering, so its
 * identity groups them; a new MessageContext is a new run, also for the same planned time (native double triggering
 * and catch-up stay separate runs) [tech-decisions/TD-064].
 *
 * Deliberately no ResetInterface: the native services reset between two messages of the same triggering must not
 * create a second run. The WeakMaps release their entries with the native objects.
 *
 * @internal
 */
final class RunIds
{
    /** @var \WeakMap<MessageContext, string> */
    private \WeakMap $runs;
    /** @var \WeakMap<ScheduleRunStamp, true> */
    private \WeakMap $issued;

    public function __construct()
    {
        $this->runs = new \WeakMap();
        $this->issued = new \WeakMap();
    }

    public function forContext(MessageContext $context): string
    {
        return $this->runs[$context] ??= self::newRunId();
    }

    public static function newRunId(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    /**
     * Marks a run stamp as created by the Insight scheduler integration of this process (manual trigger).
     */
    public function issue(ScheduleRunStamp $stamp): ScheduleRunStamp
    {
        $this->issued[$stamp] = true;

        return $stamp;
    }

    /**
     * Accepts the run stamps of an envelope that a transport delivered: a failure retry dispatches these very stamp
     * objects again and keeps its run [tech-decisions/TD-064]. A stamp created by application code is never one of them.
     */
    public function acceptReceived(Envelope $envelope): void
    {
        foreach ($envelope->all(ScheduleRunStamp::class) as $stamp) {
            if ($stamp instanceof ScheduleRunStamp && $stamp->isValid()) {
                $this->issued[$stamp] = true;
            }
        }
    }

    public function isIssued(ScheduleRunStamp $stamp): bool
    {
        return isset($this->issued[$stamp]);
    }
}
