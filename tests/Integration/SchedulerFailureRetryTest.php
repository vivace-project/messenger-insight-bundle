<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\MessageActions;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider;
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * Automatic and manual failure retries keep the scheduler run: the automatic retries, the Insight retry and the native
 * messenger:failed:retry --redispatch; the run history follows the last attempt.
 *
 * Proves [test-plan/TM-55]
 */
#[Group('scheduler')]
final class SchedulerFailureRetryTest extends InsightTestCase
{
    public function testAutomaticAndManualFailureRetriesKeepTheRun(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $trigger = $this->service('mi_test.scheduler.task_trigger');
        \assert($trigger instanceof TaskTrigger);
        $context = new ActionContext('admin', ActionSource::Backend);
        $runs = [];
        foreach ([1, 2] as $i) {
            $result = $trigger->trigger('mi_trigger', 'failing', $context);
            self::assertSame(ActionStatus::Success, $result->status, $result->reason);
            $runs[] = \is_string($result->details['run_id'] ?? null) ? $result->details['run_id'] : '';
        }
        $this->consume(['async'], 6); // two messages, three attempts each, then the failure transport
        $failed = $this->failedIds();
        self::assertCount(2, $failed);
        foreach ($runs as $run) {
            self::assertSame([1, 2, 3], array_map(static fn (array $r): ?int => self::i($r, 'attempt'), $this->ofRun($run)), 'automatic retries keep the run');
        }
        touch($this->stateDir().'/scheduled-fail-off');

        $actions = $this->service('mi_test.message_actions');
        \assert($actions instanceof MessageActions);
        self::assertSame(ActionStatus::Success, $actions->retry('failed', $failed[0], $context)->status, 'Insight retry');
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $native = new CommandTester($application->find('messenger:failed:retry'));
        $native->execute(['id' => [$failed[1]], '--force' => true, '--redispatch' => true], ['interactive' => false]);
        self::assertSame(0, $native->getStatusCode(), $native->getDisplay());
        $this->consume(['async'], 2);

        $history = $this->service('mi_test.scheduler.history');
        \assert($history instanceof ScheduleHistoryProvider);
        foreach ($runs as $run) {
            $rows = $this->ofRun($run);
            self::assertSame(['retrying', 'retrying', 'failed', 'handled'], array_column($rows, 'outcome'), 'the manual retry is a line of the same run');
            self::assertSame(['mi_trigger', 'failing', 1], [$rows[3]['schedule_name'], $rows[3]['schedule_task_id'], self::i($rows[3], 'schedule_manual')]);
            $view = array_values(array_filter($history->runs('mi_trigger', 'failing'), static fn ($v): bool => $run === $v->runId));
            self::assertSame('handled', $view[0]->status ?? null, 'the run follows the last attempt');
        }
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @phpstan-impure reads the current database state on every call
     */
    private function ofRun(string $run): array
    {
        return array_values(array_filter($this->executions(), static fn (array $row): bool => $run === ($row['schedule_run_id'] ?? null)));
    }

    /**
     * @return list<string>
     */
    private function failedIds(): array
    {
        return array_values(array_map(self::scalarText(...), $this->businessConnection()->fetchFirstColumn("SELECT id FROM messenger_messages WHERE queue_name = 'failed' ORDER BY id")));
    }
}
