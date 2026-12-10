<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleView;
use Vivace\MessengerInsightBundle\Scheduling\TaskView;

/**
 * Proof of a removed task: only a resolved definition with tasks, all of them static and unambiguous.
 *
 * Proves [test-plan/TM-80]
 */
final class ScheduleViewTest extends TestCase
{
    public function testOnlyAResolvedStaticUnambiguousNonEmptyDefinitionProvesAbsence(): void
    {
        self::assertTrue(self::view([self::task('a')])->provesTaskAbsence());
        self::assertFalse(self::view([])->provesTaskAbsence(), 'an empty definition may be temporary');
        self::assertFalse(self::view([self::task('a', TaskView::PROVIDER_DYNAMIC)])->provesTaskAbsence());
        self::assertFalse(self::view([self::task('a', ambiguous: true)])->provesTaskAbsence());
        self::assertFalse(self::view([self::task('a', invalid: true)])->provesTaskAbsence());
        self::assertFalse(self::view([self::task('a')], ScheduleView::PROVIDER_ERROR)->provesTaskAbsence());
    }

    /**
     * @param list<TaskView> $tasks
     */
    private static function view(array $tasks, string $status = ScheduleView::RESOLVED): ScheduleView
    {
        return new ScheduleView('s', $status, null, null, false, false, false, $tasks, [], []);
    }

    private static function task(string $id, string $provider = TaskView::PROVIDER_STATIC, bool $ambiguous = false, bool $invalid = false): TaskView
    {
        return new TaskView('s', $id, 'explicit', $id, $invalid, $ambiguous, $provider, [], [], 'every 1 hour', null, null, 'known', null, [], false);
    }
}
