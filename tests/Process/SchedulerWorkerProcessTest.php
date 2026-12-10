<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use PHPUnit\Framework\Attributes\Group;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Handler\ScheduledHandler;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Real native scheduler workers: run ids per native triggering shared by all messages of a task occurrence across the
 * native service reset, own traces, the relay step without execution, the redispatched copy with run, tags and
 * enqueue time, direct processing in the scheduler worker, a child dispatch without inherited run, the pause only in
 * the original step with mixed scheduler and asynchronous receivers in one worker (negative control: a naive pause
 * deletes the sent copies), native process concurrency, tracking exclusions.
 *
 * Proves [test-plan/TM-51, TM-55, TM-56, TM-59]
 */
#[Group('scheduler')]
final class SchedulerWorkerProcessTest extends InsightTestCase
{
    public function testRunIdsTrackingAndRelayInARealSchedulerWorker(): void
    {
        $this->bootApp();
        $worker = $this->console(['messenger:consume', 'scheduler_mi_run', 'async', '--time-limit=7', '--sleep=0.05'], 90);
        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        $rows = $this->executions();
        $run = static fn (string $task, string $transport): array => array_values(array_filter($rows, static fn (array $r): bool => 'mi_run' === $r['schedule_name'] && $task === $r['schedule_task_id'] && $transport === $r['transport']));

        $multi = $run('multi', 'scheduler_mi_run');
        self::assertGreaterThanOrEqual(6, \count($multi), 'at least two occurrences of three messages');
        $byRun = [];
        foreach ($multi as $row) {
            $byRun[(string) self::s($row, 'schedule_run_id')][] = $row;
        }
        foreach ($byRun as $runRows) {
            self::assertCount(3, $runRows, 'one run id for the three messages of one triggering, across the native service reset');
            self::assertCount(3, array_unique(self::col($runRows, 'trace_id')), 'each message its own trace');
            self::assertSame([1, 1, 1], self::attempts($runRows));
        }
        self::assertGreaterThanOrEqual(2, \count($byRun), 'every native triggering is a new run');

        self::assertNotEmpty($run($this->dynamicTaskId(), 'scheduler_mi_run'), 'a dynamic provider is tracked under the inspected (native) task id');
        self::assertSame([], $run('dyn-explicit', 'scheduler_mi_run'), 'an id created inside a dynamic provider is no task identity');

        $direct = $run('direct', 'scheduler_mi_run');
        self::assertNotEmpty($direct, 'direct processing in the scheduler worker is a regular execution');
        self::assertSame(['schedule', 'schedule:mi_run', 'schedule:mi_run:direct'], array_values(array_intersect(array_filter(self::a($direct[0], 'tags'), \is_string(...)), ['schedule', 'schedule:mi_run', 'schedule:mi_run:direct', 'manual'])));
        self::assertSame(0, self::i($direct[0], 'schedule_manual'));

        self::assertSame([], $run('relay', 'scheduler_mi_run'), 'the relay step creates no execution');
        $copies = $run('relay', 'async');
        self::assertNotEmpty($copies, 'the redispatched copy is tracked in the target consumer');
        self::assertSame(1, self::i($copies[0], 'attempt'), 'the relay step increments no attempt');
        self::assertNotNull($copies[0]['queued_at'], 'enqueue time observed at the native redispatch');
        self::assertNotNull($copies[0]['schedule_triggered_at']);

        $children = array_values(array_filter($rows, static fn (array $r): bool => AsyncMessage::class === $r['message_class']));
        $parents = $run('child', 'scheduler_mi_run');
        self::assertNotEmpty($children);
        self::assertNull($children[0]['schedule_run_id'], 'a child dispatch inherits no scheduler run');
        self::assertNotContains($children[0]['trace_id'], self::col($parents, 'trace_id'), 'and starts its own trace');

        $history = $this->service('mi_test.scheduler.history');
        \assert($history instanceof ScheduleHistoryProvider);
        $runs = $history->runs('mi_run', 'multi');
        self::assertSame(\count($byRun), \count($runs));
        self::assertSame(['handled', 3, true, 'unknown'], [$runs[0]->status, $runs[0]->executions, $runs[0]->observed, $runs[0]->completeness]);
    }

    public function testNativeProcessConcurrencyKeepsRunsRelayAndPauseInTheReceivingProcess(): void
    {
        $this->bootApp();
        $pauses = $this->service('mi_test.scheduler.pause_manager');
        \assert($pauses instanceof PauseManager);
        $pauses->pause('mi_run', 'direct', new ActionContext('admin', ActionSource::Backend));
        $worker = $this->console(['messenger:consume', 'scheduler_mi_run', 'async', '--concurrency=2', '--time-limit=7', '--sleep=0.05'], 90);
        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        $rows = $this->executions();
        $multi = array_values(array_filter($rows, static fn (array $r): bool => 'multi' === $r['schedule_task_id']));
        self::assertGreaterThanOrEqual(3, \count($multi));
        self::assertNotSame([], array_filter(self::col($multi, 'worker'), static fn (?string $w): bool => null !== $w && str_contains($w, '>')), 'executed by executors of the native process concurrency');
        $byRun = [];
        foreach ($multi as $row) {
            $byRun[(string) self::s($row, 'schedule_run_id')][] = $row;
        }
        foreach ($byRun as $runRows) {
            self::assertLessThanOrEqual(3, \count($runRows), 'one run id per triggering, assigned in the receiving process');
        }
        self::assertContains(3, array_map(\count(...), $byRun), 'all three messages of a triggering share the run');
        self::assertSame([], array_values(array_filter($rows, static fn (array $r): bool => 'relay' === $r['schedule_task_id'] && 'scheduler_mi_run' === $r['transport'])), 'the relay step creates no execution');
        $copies = array_values(array_filter($rows, static fn (array $r): bool => 'relay' === $r['schedule_task_id'] && 'async' === $r['transport']));
        self::assertNotSame([], $copies);
        self::assertSame(1, self::i($copies[0], 'attempt'));
        self::assertSame([], array_values(array_filter($rows, static fn (array $r): bool => 'direct' === $r['schedule_task_id'])), 'the paused task is suppressed in the receiving process');
        $store = $this->service('mi_test.scheduler.pause_store');
        \assert($store instanceof PauseStore);
        self::assertGreaterThan(0, $store->find('mi_run', 'direct')->skippedCount ?? 0);
    }

    public function testThePauseActsOnlyInTheOriginalStepWithMixedReceivers(): void
    {
        $this->bootApp();
        // relay copies are sent by a scheduler-only worker and stay in the async queue
        $first = $this->console(['messenger:consume', 'scheduler_mi_run', '--time-limit=3', '--sleep=0.05'], 60);
        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        $queued = $this->relayCopies();
        self::assertGreaterThan(0, $queued, 'sent relay copies');
        $pauses = $this->service('mi_test.scheduler.pause_manager');
        \assert($pauses instanceof PauseManager);
        $pauses->pause('mi_run', 'relay', new ActionContext('admin', ActionSource::Backend));
        $pauses->pause('mi_run', 'direct', new ActionContext('admin', ActionSource::Backend));
        $dynamic = $this->dynamicTaskId();
        $pauses->pause('mi_run', $dynamic, new ActionContext('admin', ActionSource::Backend));
        $handledBefore = \count(ScheduledHandler::handled($this->stateDir()));

        // one worker with the scheduler receiver and the asynchronous receiver
        $mixed = $this->console(['messenger:consume', 'scheduler_mi_run', 'async', '--time-limit=5', '--sleep=0.05'], 60);
        self::assertSame(0, $mixed->getExitCode(), $mixed->getErrorOutput());
        $handled = \array_slice(ScheduledHandler::handled($this->stateDir()), $handledBefore);
        self::assertSame($queued, \count(array_keys($handled, 'relay', true)), 'already sent copies are processed in the target consumer, never canceled there');
        self::assertSame(0, $this->relayCopies(), 'and no new copy while the task is paused');
        self::assertNotContains('direct', $handled, 'the paused task is suppressed in its original step');
        self::assertNotContains('dyn', $handled, 'a task pause under the inspected id also suppresses a dynamic provider with inner explicit ids');
        self::assertContains('m1', $handled, 'other tasks of the schedule run');
        $store = $this->service('mi_test.scheduler.pause_store');
        \assert($store instanceof PauseStore);
        self::assertGreaterThan(0, $store->find('mi_run', 'direct')->skippedCount ?? 0, 'suppressed messages counted on the task scope');
        self::assertGreaterThan(0, $store->find('mi_run', 'relay')->skippedCount ?? 0, 'suppressed relay steps counted');
        self::assertSame([], array_values(array_filter($this->executions(), static fn (array $r): bool => 'skipped' === $r['outcome'])), 'pause skips are no executions');
    }

    public function testNegativeControlANaivePauseDeletesSentCopies(): void
    {
        $token = 'mi_naive_'.bin2hex(random_bytes(3));
        $this->bootApp(['token' => $token]);
        $first = $this->console(['messenger:consume', 'scheduler_mi_run', '--time-limit=3', '--sleep=0.05'], 60);
        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        self::assertGreaterThan(0, $this->relayCopies(), 'sent relay copies (with their native ScheduledStamp)');
        // a pause on PreRunEvent without phase binding, in the target consumer
        $this->bootApp(['token' => $token, 'keep_state' => true, 'no_schema' => true, 'naive_pause_listener' => true]);
        $consumer = $this->console(['messenger:consume', 'async', '--time-limit=3', '--sleep=0.05'], 60);
        self::assertSame(0, $consumer->getExitCode(), $consumer->getErrorOutput());
        self::assertSame(0, $this->relayCopies(), 'the native reject removed the copies');
        self::assertNotContains('relay', ScheduledHandler::handled($this->stateDir()), 'and they were never processed: the reason for the phase binding');
    }

    private function relayCopies(): int
    {
        return $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'async' AND body LIKE '%ScheduledMessage%relay%'");
    }

    public function testTrackingExclusionsApplyInTheSchedulerPath(): void
    {
        $this->bootApp(['insight' => ['tracking' => ['exclude' => [ScheduledMessage::class]]]]);
        $worker = $this->console(['messenger:consume', 'scheduler_mi_run', 'async', '--time-limit=4', '--sleep=0.05'], 60);
        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        self::assertNotEmpty(ScheduledHandler::handled($this->stateDir()), 'processed');
        self::assertSame([], array_values(array_filter($this->executions(), static fn (array $r): bool => ScheduledMessage::class === $r['message_class'])), 'excluded: no execution in the original step and in the target consumer');
    }

    private function dynamicTaskId(): string
    {
        $inspector = $this->service('mi_test.scheduler.inspector');
        \assert($inspector instanceof ScheduleInspector);
        foreach ($inspector->schedule('mi_run')->tasks as $task) {
            if ($task->isDynamic()) {
                return $task->id;
            }
        }
        self::fail('no dynamic task');
    }
}
