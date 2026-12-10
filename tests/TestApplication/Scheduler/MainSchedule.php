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
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Inspection variety: explicit and native ids, cron in UTC and Europe/Zurich with jitter, periodic with and
 * without anchor, callback trigger, dynamic provider, multi-message static provider, explicit task transports, an
 * invalid explicit id.
 */
#[AsSchedule('mi_main')]
final class MainSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        SchedulerProbe::$getSchedule['mi_main'] = (SchedulerProbe::$getSchedule['mi_main'] ?? 0) + 1;

        return (new Schedule())->add(
            RecurringMessage::cron('*/5 * * * *', new Envelope(new ScheduledMessage('cron'), [new ScheduleTaskIdStamp('report.daily')])),
            RecurringMessage::every('1 hour', new ScheduledMessage('periodic'), '2026-01-01T00:00:00+00:00'),
            RecurringMessage::every('10 minutes', new ScheduledMessage('no-anchor')),
            RecurringMessage::cron('30 2 * * *', new ScheduledMessage('zurich'), 'Europe/Zurich')->withJitter(30),
            RecurringMessage::trigger(new CallbackTrigger(static function (\DateTimeImmutable $run): \DateTimeImmutable {
                ++SchedulerProbe::$callbackTriggerCalls;

                return $run->modify('+1 day');
            }, 'daily callback'), new ScheduledMessage('callback')),
            RecurringMessage::trigger(CronExpressionTrigger::fromSpec('0 * * * *'), new CallbackMessageProvider(static function (): iterable {
                ++SchedulerProbe::$factoryCalls;

                return [new ScheduledMessage('dynamic')];
            }, 'dynamic-provider')),
            RecurringMessage::every('2 hours', new RedispatchMessage(new ScheduledMessage('redispatch'), 'async_b'), '2026-01-01T00:00:00+00:00'),
            RecurringMessage::every('3 hours', new Envelope(new ScheduledMessage('invalid-id'), [new ScheduleTaskIdStamp('-not valid')]), '2026-01-01T00:00:00+00:00'),
        );
    }
}
