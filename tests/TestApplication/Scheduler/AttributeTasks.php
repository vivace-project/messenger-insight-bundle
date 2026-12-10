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
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;

/**
 * Attribute-based tasks (native ServiceCallMessage) of the schedule "mi_attr"; the cleanup task logs its runs.
 */
final class AttributeTasks
{
    public function __construct(#[Autowire(param: 'mi_test.state_dir')] private readonly string $stateDir)
    {
    }

    #[AsCronTask('0 5 * * *', schedule: 'mi_attr')]
    public function nightly(): void
    {
    }

    #[AsPeriodicTask(frequency: 3600, from: '2026-01-01T00:00:00+00:00', schedule: 'mi_attr', stamps: [ScheduleTaskIdStamp::class => ['attr.cleanup']])]
    public function cleanup(): void
    {
        file_put_contents($this->stateDir.'/scheduled-command.log', "service cleanup\n", \FILE_APPEND | \LOCK_EX);
    }
}
