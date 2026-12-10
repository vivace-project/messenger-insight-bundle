<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;

/**
 * Scheduler tracking in the positively identified original scheduler step [tech-decisions/TD-065].
 *
 * Before the native DispatchSchedulerEventListener (priority 0) and the Insight tracking listener: the received
 * scheduled envelope gets a ScheduleRunStamp (run of the native triggering) and its own TraceStamp, so a native
 * redispatch sends both with the copy. The relay step itself creates no execution and no attempt (no handler runs).
 * The phase of every scheduled delivery is bound to its message object for the pause listener. Fail-open: an error
 * leaves the envelope unchanged and the phase unknown.
 *
 * @internal
 */
final class ScheduleTrackingListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly SchedulerReceivers $receivers,
        private readonly RunIds $runIds,
        private readonly DeliveryPhases $phases,
        private readonly TaskIdResolver $taskIds,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // the native listener dispatches PreRunEvent at priority 0, between binding and release
        return [WorkerMessageReceivedEvent::class => [['onReceived', 100], ['onReceivedDone', -1000]]];
    }

    /**
     * The phase belongs to exactly this delivery: released after the native PreRunEvent, also when it was canceled
     * (no later native worker event follows a canceled delivery).
     */
    public function onReceivedDone(WorkerMessageReceivedEvent $event): void
    {
        if (null !== $event->getEnvelope()->last(ScheduledStamp::class)) {
            $this->phases->release($event->getEnvelope()->getMessage());
        }
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        // every delivery, also the native failure retry worker: a redispatch of this envelope keeps its run
        $this->runIds->acceptReceived($envelope);
        $scheduled = $envelope->last(ScheduledStamp::class);
        if (null === $scheduled) {
            return;
        }
        $message = $envelope->getMessage();
        try {
            $context = $scheduled->messageContext;
            $original = $this->receivers->isOriginalStep($event->getReceiverName(), $context->name);
            $run = null;
            if ($original) {
                // always the integration's own values (the last stamp wins): a run or trace stamp in a static task
                // definition would otherwise join every triggering into one run or trace
                [$taskId, $source] = $this->taskIds->forContext($context);
                $run = new ScheduleRunStamp($this->runIds->forContext($context), $context->name, $taskId, (int) $context->triggeredAt->format('Uv'), false, $source);
                $event->addStamps($run, new TraceStamp(Uuid::v7()->toRfc4122(), (int) floor(microtime(true) * 1000)));
            }
            $this->phases->bind($message, $original, $run);
        } catch (\Throwable) {
            $this->phases->release($message);
        }
    }
}
