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
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Two tasks with the same explicit id (ambiguous: task actions refused) and one unique task.
 */
#[AsSchedule('mi_dup')]
final class DupSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(
            RecurringMessage::cron('0 1 * * *', new Envelope(new ScheduledMessage('dup-a'), [new ScheduleTaskIdStamp('same')])),
            RecurringMessage::cron('0 2 * * *', new Envelope(new ScheduledMessage('dup-b'), [new ScheduleTaskIdStamp('same')])),
            RecurringMessage::cron('0 3 * * *', new Envelope(new ScheduledMessage('unique'), [new ScheduleTaskIdStamp('unique')])),
        );
    }
}
