<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Scheduling\RunView;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * The native scheduler redispatch into a transport with the native outbox and into one with the native inbox: the run
 * stays on the business execution; outbox storage and relay create no execution; an inbox duplicate is a skip record
 * of the same run without an attempt and does not change the run status.
 *
 * Proves [test-plan/TM-56]
 */
#[Group('scheduler')]
final class SchedulerInboxOutboxTest extends InsightTestCase
{
    public function testTheRedispatchThroughTheNativeOutbox(): void
    {
        $this->app('pol_target', ['pol_target' => ['dsn' => 'doctrine://default?queue_name=pol_target&auto_setup=true', 'outbox' => 'doctrine://default?queue_name=pol_outbox&auto_setup=true']]);
        $this->consume(['scheduler_mi_run'], 50, 3);
        self::assertSame([], $this->relayed(), 'outbox storage: no execution');
        self::assertGreaterThan(0, $this->queued('pol_outbox'));
        $this->consume(['pol_target.outbox'], 50, 2); // native relay into the target
        self::assertSame([], $this->relayed(), 'outbox relay: no execution');
        $this->consume(['pol_target'], 50, 2);
        $rows = $this->relayed();
        self::assertNotSame([], $rows);
        foreach ($rows as $row) {
            self::assertSame(['relay', '1', 'handled'], [self::s($row, 'schedule_task_id'), self::s($row, 'attempt'), self::s($row, 'outcome')]);
            self::assertNotNull(self::s($row, 'schedule_run_id'), 'the run stays on the business execution');
            self::assertNotNull(self::s($row, 'queued_at'), 'queue time set by the relay into the target');
        }
    }

    public function testAnInboxDuplicateOfAScheduledMessageIsASkipOfTheSameRun(): void
    {
        $this->app('pol_inbox', ['pol_inbox' => ['dsn' => 'doctrine://default?queue_name=pol_inbox&auto_setup=true', 'inbox' => ['enabled' => true]]], ['identity_stamps' => true]);
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        (new CommandTester($application->find('messenger:setup-transports')))->execute([]);
        $this->consume(['scheduler_mi_run'], 50, 3);
        $stored = $this->businessConnection()->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'pol_inbox' ORDER BY id LIMIT 1");
        self::assertIsArray($stored);
        $this->consume(['pol_inbox'], 50, 2);
        $now = new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC'));
        $this->businessConnection()->insert('messenger_messages', ['body' => $stored['body'], 'headers' => $stored['headers'], 'queue_name' => 'pol_inbox', 'created_at' => $now, 'available_at' => $now, 'delivered_at' => null], ['created_at' => Types::DATETIME_IMMUTABLE, 'available_at' => Types::DATETIME_IMMUTABLE]);
        $this->consume(['pol_inbox'], 1, 2);

        $skips = array_values(array_filter($this->relayed(), static fn (array $row): bool => 'skipped' === $row['outcome']));
        self::assertCount(1, $skips, 'the redelivered copy is a skip record');
        $run = self::s($skips[0], 'schedule_run_id');
        $handled = array_values(array_filter($this->relayed(), static fn (array $row): bool => 'handled' === $row['outcome'] && $run === self::s($row, 'schedule_run_id')));
        self::assertCount(1, $handled, 'skip and business execution belong to the same run');
        self::assertSame([null, 'inbox_duplicate', 'relay', 'mi_run'], [self::s($skips[0], 'attempt'), self::s($skips[0], 'skip_reason'), self::s($skips[0], 'schedule_task_id'), self::s($skips[0], 'schedule_name')]);
        self::assertSame(['schedule', 'schedule:mi_run', 'schedule:mi_run:relay'], $skips[0]['tags'], 'the technical scheduler tags of the run');
        $history = $this->service('mi_test.scheduler.history');
        \assert($history instanceof ScheduleHistoryProvider);
        $runs = array_values(array_filter($history->runs('mi_run'), static fn (RunView $view): bool => $run === $view->runId));
        self::assertSame('handled', $runs[0]->status ?? null, 'an inbox skip does not override the handled run');
    }

    /**
     * @param array<string, mixed> $transports
     * @param array<string, mixed> $messenger
     */
    private function app(string $relay, array $transports, array $messenger = []): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]], 'relay_transport' => $relay, 'messenger' => ['transports' => $transports] + $messenger]);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @phpstan-impure reads the current database state on every call
     */
    private function relayed(): array
    {
        return array_values(array_filter($this->executions(), static fn (array $row): bool => 'relay' === ($row['schedule_task_id'] ?? null)));
    }

    private function queued(string $queue): int
    {
        $count = $this->businessConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);

        return is_numeric($count) ? (int) $count : 0;
    }
}
