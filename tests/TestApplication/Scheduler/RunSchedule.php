<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Real scheduler worker: every 2 seconds a directly processed task, a task redispatched to "async", a task with
 * three messages, a task whose handler dispatches a child message (explicit ids for stable assertions) and a dynamic
 * provider with an explicit id created inside it. The relay
 * target is selectable for the broker tests (kernel option relay_transport).
 */
#[AsSchedule('mi_run')]
final class RunSchedule implements ScheduleProviderInterface
{
    public function __construct(
        #[Autowire(param: 'mi_test.relay_transport')] private readonly string $relayTransport = 'async',
    ) {
    }

    public function getSchedule(): Schedule
    {
        $from = '2026-01-01T00:00:00+00:00';

        return (new Schedule())->add(
            RecurringMessage::every('2 seconds', new Envelope(new ScheduledMessage('direct'), [new ScheduleTaskIdStamp('direct')]), $from),
            RecurringMessage::every('2 seconds', new RedispatchMessage(new Envelope(new ScheduledMessage('relay'), [new ScheduleTaskIdStamp('relay')]), $this->relayTransport), $from),
            RecurringMessage::trigger(
                RecurringMessage::every('2 seconds', new ScheduledMessage('x'), $from)->getTrigger(),
                new StaticMessageProvider([
                    new Envelope(new ScheduledMessage('m1'), [new ScheduleTaskIdStamp('multi')]),
                    new Envelope(new ScheduledMessage('m2'), [new ScheduleTaskIdStamp('multi')]),
                    new Envelope(new ScheduledMessage('m3'), [new ScheduleTaskIdStamp('multi')]),
                ], 'multi'),
            ),
            RecurringMessage::every('2 seconds', new Envelope(new ScheduledMessage('child'), [new ScheduleTaskIdStamp('child')]), $from),
            // a dynamic provider: the explicit id created inside it is no known task identity (native id applies)
            RecurringMessage::trigger(
                RecurringMessage::every('2 seconds', new ScheduledMessage('y'), $from)->getTrigger(),
                new CallbackMessageProvider(static fn (): array => [new Envelope(new ScheduledMessage('dyn'), [new ScheduleTaskIdStamp('dyn-explicit')])], 'dyn'),
            ),
        );
    }
}
