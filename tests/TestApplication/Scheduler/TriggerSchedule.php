<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncTransportMessage;

/**
 * Tasks for the manual trigger (all daily cron, never due during a test).
 */
#[AsSchedule('mi_trigger')]
final class TriggerSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        $id = static fn (string $id, object $message): Envelope => new Envelope($message, [new ScheduleTaskIdStamp($id)]);

        return (new Schedule())->add(
            RecurringMessage::cron('0 4 * * *', $id('one', new ScheduledMessage('one'))),
            RecurringMessage::cron('0 4 * * *', new StaticMessageProvider([$id('many', new ScheduledMessage('many-1')), $id('many', new ScheduledMessage('many-2')), $id('many', new ScheduledMessage('many-3'))], 'many')),
            RecurringMessage::cron('0 4 * * *', new StaticMessageProvider(array_map(static fn (int $i): Envelope => $id('limit', new ScheduledMessage('limit-'.$i)), range(1, 101)), 'limit')),
            RecurringMessage::cron('0 4 * * *', new StaticMessageProvider(array_map(static fn (int $i): Envelope => $id('hundred', new ScheduledMessage('hundred-'.$i)), range(1, 100)), 'hundred')),
            RecurringMessage::cron('0 4 * * *', new StaticMessageProvider([], 'empty')),
            RecurringMessage::cron('0 4 * * *', new CallbackMessageProvider(static function (): \Generator {
                ++SchedulerProbe::$factoryCalls;
                foreach (range(1, 3) as $i) {
                    if (null !== SchedulerProbe::$failAfter && $i > SchedulerProbe::$failAfter) {
                        throw new \RuntimeException('provider failure');
                    }
                    yield new ScheduledMessage('dynamic-'.$i);
                }
            }, 'dynamic')),
            RecurringMessage::cron('0 4 * * *', $id('sync', new SyncTransportMessage('sync'))),
            RecurringMessage::cron('0 4 * * *', new RedispatchMessage($id('explicit', new ScheduledMessage('explicit')), 'async_b')),
            RecurringMessage::cron('0 4 * * *', $id('unrouted', new ActionMessage('unrouted'))),
            RecurringMessage::cron('0 4 * * *', $id('excluded', new ScheduledMessage('excluded'))),
            RecurringMessage::cron('0 4 * * *', $id('failing', new ScheduledMessage('failing', fail: true))),
        );
    }
}
