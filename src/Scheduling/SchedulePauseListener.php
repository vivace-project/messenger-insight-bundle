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
use Symfony\Component\Scheduler\Event\PreRunEvent;

/**
 * Insight pause through the native PreRunEvent, only in the positively identified original scheduler step of this
 * delivery [tech-decisions/TD-066].
 *
 * A redispatched copy keeps its ScheduledStamp; the native listener dispatches PreRunEvent again in the target consumer,
 * where a cancel would reject the already sent message. Unknown phase: no cancel. Pause skips are no executions; they
 * are counted on the most specific active scope of the observed generation. Limits: message
 * factory code may already have run, other PreRunEvent listeners and schedule callbacks are not necessarily
 * suppressed. Fail-open apart from the configured initial strategy.
 *
 * @internal
 */
final class SchedulePauseListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly DeliveryPhases $phases,
        private readonly PauseStore $store,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [PreRunEvent::class => ['onPreRun', 1000]];
    }

    public function onPreRun(PreRunEvent $event): void
    {
        try {
            $run = $this->phases->originalRun($event->getMessage());
            if (null === $run) {
                return; // target consumer of a sent message, or an unknown phase: never canceled
            }
            $decision = $this->store->decide($run->scheduleName, $run->taskId);
            if (!$decision->paused) {
                return;
            }
            $event->shouldCancel(true);
            $this->store->recordSkip($decision);
        } catch (\Throwable) {
            // fail-open: the message is processed
        }
    }
}
