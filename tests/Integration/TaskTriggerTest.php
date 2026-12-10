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
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\ScheduleTriggeredEvent;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler\SchedulerProbe;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ActionEventProbe;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ControllableLockStore;

/**
 * Manual scheduler trigger: binding order, audit-first, message limit before the first send, complete routing check,
 * send safeguard, lock loss, no native scheduler events or ScheduledStamp, own run identity in the journal, the same
 * rules for every source, listener isolation and no forged scheduler runs.
 *
 * Proves [test-plan/TM-52, TM-56, TM-105, TM-109]
 */
#[Group('scheduler')]
final class TaskTriggerTest extends InsightTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SchedulerProbe::reset();
    }

    protected function tearDown(): void
    {
        AuditFaultConnection::reset();
        ControllableLockStore::reset();
        ActionEventProbe::reset();
        parent::tearDown();
    }

    public function testATriggerSendsAsynchronouslyWithAnOwnRunAndNoNativeSchedulerSemantics(): void
    {
        $this->boot();
        $result = $this->trigger()->trigger('mi_trigger', 'one', $this->context());
        self::assertSame([ActionStatus::Success, 'triggered', 'success', 1], [$result->status, $result->reason, $result->auditStatus, $result->details['sent'] ?? null], $result->reason);
        $runId = \is_string($result->details['run_id'] ?? null) ? $result->details['run_id'] : '';
        self::assertTrue(Uuid::isValid($runId));
        self::assertSame('7', $runId[14] ?? null, 'UUIDv7 run id');
        $copies = $this->queue('async');
        self::assertCount(1, $copies, 'sent asynchronously; no handler ran in this process');
        $envelope = $this->decode('async', $copies[0]);
        $run = $envelope->last(ScheduleRunStamp::class);
        self::assertNotNull($run);
        self::assertSame([$runId, 'mi_trigger', 'one', true, 'explicit'], [$run->runId, $run->scheduleName, $run->taskId, $run->manual, $run->taskIdSource]);
        self::assertNull($envelope->last(ScheduledStamp::class), 'no ScheduledStamp');
        self::assertSame([], SchedulerProbe::$nativeEvents, 'no native scheduler event');
        self::assertNotNull($envelope->last(TraceStamp::class), 'an own trace per message');

        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        self::assertSame(['mi_trigger', 'one', 1, 1], [$row['schedule_name'], $row['schedule_task_id'], self::i($row, 'schedule_manual'), self::i($row, 'attempt')]);
        self::assertSame($runId, self::s($row, 'schedule_run_id'), 'run id in the journal');
        self::assertSame(['schedule', 'schedule:mi_trigger', 'schedule:mi_trigger:one', 'manual'], array_values(array_intersect(array_filter(self::a($row, 'tags'), \is_string(...)), ['schedule', 'schedule:mi_trigger', 'schedule:mi_trigger:one', 'manual'])), 'technical tags of the integration');

        $second = $this->trigger()->trigger('mi_trigger', 'one', $this->context());
        self::assertNotSame($runId, $second->details['run_id'] ?? null, 'every manual trigger is a new run');
    }

    public function testNativeServiceCallAndRunCommandTasksKeepTheirNativeSemantics(): void
    {
        // the application signs every message of the target transport, as native Messenger requires for these messages
        $this->boot(extra: ['messenger' => ['transports' => ['async' => ['dsn' => 'doctrine://default?queue_name=async&auto_setup=true', 'sign' => true], 'failed' => ['dsn' => 'doctrine://default?queue_name=failed&auto_setup=true', 'sign' => true]]]]);
        $inspector = $this->service('mi_test.scheduler.inspector');
        \assert($inspector instanceof \Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector);
        $command = null;
        foreach ($inspector->schedule('mi_attr')->tasks as $task) {
            if (\in_array(RunCommandMessage::class, $task->messageClasses, true)) {
                $command = $task->id;
            }
        }
        self::assertNotNull($command, 'an attribute command task is inspected as native RunCommandMessage');
        foreach (['attr.cleanup', $command] as $task) {
            $result = $this->trigger()->trigger('mi_attr', $task, $this->context());
            self::assertSame([ActionStatus::Success, ['async']], [$result->status, $result->details['senders'] ?? null], $result->reason);
        }
        self::assertSame([], $this->commandLog(), 'nothing ran in the administrative process');
        $this->consume(['async'], 2);
        self::assertSame(['service cleanup', 'command cron'], $this->commandLog(), 'the native handlers call the service method and run the command with its arguments');
        $rows = $this->executions();
        self::assertSame([['mi_attr', 'attr.cleanup', 1], ['mi_attr', $command, 1]], array_map(static fn (array $r): array => [$r['schedule_name'], $r['schedule_task_id'], self::i($r, 'schedule_manual')], $rows));
    }

    public function testTheMessageLimitAndEmptyOrFailingGenerationSendNothing(): void
    {
        $this->boot();
        $many = $this->trigger()->trigger('mi_trigger', 'many', $this->context());
        self::assertSame([ActionStatus::Success, 3], [$many->status, $many->details['sent'] ?? null]);
        $runs = array_map(fn (array $row): ?string => $this->decode('async', $row)->last(ScheduleRunStamp::class)?->runId, $this->queue('async'));
        $traces = array_map(fn (array $row): ?string => $this->decode('async', $row)->last(TraceStamp::class)?->traceId, $this->queue('async'));
        self::assertCount(1, array_unique($runs), 'one run for all messages of the trigger');
        self::assertCount(3, array_unique($traces), 'each message its own trace');
        self::assertSame(100, $this->trigger()->trigger('mi_trigger', 'hundred', $this->context())->details['sent'] ?? null, 'up to the maximum');
        $before = \count($this->queue('async'));
        $limit = $this->trigger()->trigger('mi_trigger', 'limit', $this->context());
        self::assertSame([ActionStatus::Failed, 'message_limit_exceeded', 101, 'failed'], [$limit->status, $limit->reason, $limit->details['generated'] ?? null, $limit->auditStatus], 'max + 1 generated');
        self::assertCount($before, $this->queue('async'), 'no partial set sent');
        $empty = $this->trigger()->trigger('mi_trigger', $this->taskId(static fn (\Vivace\MessengerInsightBundle\Scheduling\TaskView $t): bool => !$t->isDynamic() && [] === $t->messageClasses), $this->context());
        self::assertSame([ActionStatus::Failed, 'no_messages'], [$empty->status, $empty->reason]);

        self::assertSame('dynamic_provider_not_allowed', $this->trigger()->trigger('mi_trigger', $this->dynamicId(), $this->context())->reason);
        self::assertSame(0, SchedulerProbe::$factoryCalls, 'a dynamic provider is not called without release');
        $this->boot(['scheduler' => ['trigger' => ['allow_dynamic_providers' => true]]]);
        SchedulerProbe::$failAfter = 1;
        $failed = $this->trigger()->trigger('mi_trigger', $this->dynamicId(), $this->context());
        self::assertSame([ActionStatus::Failed, 'provider_error', 0], [$failed->status, $failed->reason, $failed->details['sent'] ?? 0]);
        self::assertSame([], $this->queue('async'), 'nothing sent after a provider failure');
        SchedulerProbe::$failAfter = null;
        self::assertSame(3, $this->trigger()->trigger('mi_trigger', $this->dynamicId(), $this->context())->details['sent'] ?? null, 'released dynamic provider');
    }

    public function testTheRoutingIsCheckedCompletelyBeforeTheFirstSend(): void
    {
        $this->boot();
        $sync = $this->trigger()->trigger('mi_trigger', 'sync', $this->context());
        self::assertSame([ActionStatus::Failed, 'sync_sender', 0], [$sync->status, $sync->reason, $sync->details['sent'] ?? null], 'no synchronous execution in the administrative process');
        $explicit = $this->trigger()->trigger('mi_trigger', 'explicit', $this->context());
        self::assertSame([ActionStatus::Success, 1], [$explicit->status, $explicit->details['sent'] ?? null]);
        self::assertCount(1, $this->queue('async_b'), 'explicit task transports');
        self::assertSame(ActionStatus::Success, $this->trigger()->trigger('mi_trigger', 'unrouted', $this->context())->status, 'configured fallback transport');
        self::assertSame('transport_override_not_allowed', $this->trigger()->trigger('mi_trigger', 'one', $this->context(), 'async_b')->reason);
        self::assertSame([], SchedulerProbe::$nativeEvents);

        $this->boot(['scheduler' => ['trigger' => ['default_transport' => null, 'excluded_tasks' => ['mi_trigger:excluded'], 'allow_transport_override' => true, 'allowed_transports' => ['async_b']]]]);
        self::assertSame('no_sender', $this->trigger()->trigger('mi_trigger', 'unrouted', $this->context())->reason, 'without a route and a fallback: refused');
        self::assertSame('task_excluded', $this->trigger()->trigger('mi_trigger', 'excluded', $this->context())->reason);
        self::assertSame(ActionStatus::Success, $this->trigger()->trigger('mi_trigger', 'one', $this->context(), 'async_b')->status, 'released override');
        self::assertCount(1, $this->queue('async_b'));
        self::assertSame('ambiguous_task', $this->trigger()->trigger('mi_dup', 'same', $this->context())->reason);
        self::assertSame('unknown_task', $this->trigger()->trigger('mi_trigger', 'nope', $this->context())->reason);
        self::assertSame([], $this->auditsWith('ambiguous_task'), 'refusals before the audit step create no entry');
    }

    public function testAuditFirstLockLossAndTransactions(): void
    {
        $server = getenv('MI_TEST_DATABASE_URL');
        $this->boot(['scheduler' => ['trigger' => ['allow_dynamic_providers' => true]]], ['journal_url' => \is_string($server) && '' !== $server ? $server : 'sqlite:///%mi_test.state_dir%/journal.db', 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['wrapper_class' => AuditFaultConnection::class]]]]]]);
        AuditFaultConnection::$failInsert = true;
        $refused = $this->trigger()->trigger('mi_trigger', $this->dynamicId(), $this->context());
        AuditFaultConnection::$failInsert = false;
        self::assertSame([ActionStatus::Failed, 'audit_unavailable'], [$refused->status, $refused->reason]);
        self::assertSame(0, SchedulerProbe::$factoryCalls, 'nothing generated without the durable audit entry');
        self::assertSame([], $this->queue('async'), 'nothing sent');

        $locks = $this->service('mi_test.locks');
        \assert($locks instanceof InsightLocks);
        $held = $locks->acquire('schedule-trigger.'.PauseStore::scopeKey('mi_trigger', 'one'), 0.5);
        self::assertNotNull($held);
        self::assertSame('lock_timeout', $this->trigger()->trigger('mi_trigger', 'one', $this->context())->reason, 'a concurrent manual trigger of the task');
        $locks->release($held);

        $this->businessConnection()->beginTransaction();
        self::assertSame('target_transaction_open', $this->trigger()->trigger('mi_trigger', 'one', $this->context())->reason);
        $this->businessConnection()->rollBack();
    }

    public function testNoFurtherSendAfterALostLock(): void
    {
        $insight = ['locking' => ['store' => 'mi_test', 'lease' => 10.0], 'journal' => ['timeouts' => ['connect' => 1, 'read' => 2]]];
        $this->boot($insight, ['controllable_lock' => true]);
        self::assertSame('lease_not_safe', $this->trigger()->trigger('mi_trigger', 'many', $this->context())->reason, 'expiring store without operation budgets');
        $insight['transports'] = ['overrides' => ['async' => ['operation_timeout' => 2.0]]];
        $this->boot($insight, ['controllable_lock' => true]);
        // refresh #0: acquisition, #1: after the new resolution, #2: before the first send, #3: before the second
        ControllableLockStore::$loseAfterRefreshes = 3;
        $partial = $this->trigger()->trigger('mi_trigger', 'many', $this->context());
        self::assertSame([ActionStatus::Partial, 'lock_lost_during_action', 1, 'partial'], [$partial->status, $partial->reason, $partial->details['sent'] ?? null, $partial->auditStatus]);
        self::assertCount(1, $this->queue('async'), 'no send after the lost lock');
    }

    public function testEventsListenerIsolationSourcesPausesAndForgedRuns(): void
    {
        $this->boot();
        ActionEventProbe::$fail = true;
        $result = $this->trigger()->trigger('mi_trigger', 'one', $this->context(ActionSource::Api));
        self::assertSame([ActionStatus::Success, 'success'], [$result->status, $result->auditStatus], 'a failing listener changes neither the result nor the audit');
        self::assertSame([ScheduleTriggeredEvent::class, AdministrativeActionCompletedEvent::class], array_map(get_class(...), ActionEventProbe::$events));
        $event = ActionEventProbe::$events[0];
        \assert($event instanceof ScheduleTriggeredEvent);
        self::assertSame(['mi_trigger', 'one', 1, 'api'], [$event->schedule, $event->taskId, $event->sent, $event->source->value]);
        $reasons = [];
        foreach (ActionSource::cases() as $source) {
            $reasons[$source->value] = $this->trigger()->trigger('mi_trigger', 'sync', $this->context($source))->reason;
        }
        self::assertSame(['backend' => 'sync_sender', 'cli' => 'sync_sender', 'api' => 'sync_sender'], $reasons, 'no unprotected variant for any source');

        $pauses = $this->service('mi_test.scheduler.pause_manager');
        \assert($pauses instanceof PauseManager);
        $pauses->pause('mi_trigger', 'one', $this->context());
        $paused = $this->trigger()->trigger('mi_trigger', 'one', $this->context());
        self::assertSame([ActionStatus::Success, true], [$paused->status, $paused->details['paused'] ?? null], 'a manual trigger stays allowed with a hint');

        // ordinary application code can neither fake a scheduler run nor reserved scheduler tags
        $this->bus()->dispatch(new Envelope(new ScheduledMessage('forged'), [new ScheduleRunStamp(Uuid::v7()->toRfc4122(), 'mi_trigger', 'one', 1_700_000_000_000, true), new TagsStamp('schedule:fake', 'manual', 'business')]));
        $stored = array_values(array_filter($this->queue('async'), fn (array $row): bool => 'forged' === $this->message($row)->id));
        self::assertNull($this->decode('async', $stored[0])->last(ScheduleRunStamp::class), 'run stamp of an ordinary dispatch removed');
        $this->consume(['async'], \count($this->queue('async')));
        $forged = array_values(array_filter($this->executions(), static fn (array $row): bool => null === $row['schedule_run_id'] && \in_array('business', self::a($row, 'tags'), true)));
        self::assertCount(1, $forged);
        self::assertSame(['business'], self::a($forged[0], 'tags'), 'reserved tags of business sources filtered');
    }

    /**
     * @param array<string, mixed> $insight
     * @param array<string, mixed> $extra
     */
    private function boot(array $insight = [], array $extra = []): void
    {
        $this->bootApp(['insight' => array_replace_recursive(['workers' => ['enabled' => false]], $insight)] + $extra);
        ActionEventProbe::reset();
        ControllableLockStore::reset();
        SchedulerProbe::reset();
    }

    /**
     * @return list<string>
     */
    private function commandLog(): array
    {
        $file = $this->stateDir().'/scheduled-command.log';

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    private function trigger(): TaskTrigger
    {
        $trigger = $this->service('mi_test.scheduler.task_trigger');
        \assert($trigger instanceof TaskTrigger);

        return $trigger;
    }

    private function dynamicId(): string
    {
        return $this->taskId(static fn (\Vivace\MessengerInsightBundle\Scheduling\TaskView $t): bool => $t->isDynamic());
    }

    /**
     * Native id of the first mi_trigger task matching the condition (tasks without an explicit id).
     *
     * @param \Closure(\Vivace\MessengerInsightBundle\Scheduling\TaskView): bool $condition
     */
    private function taskId(\Closure $condition): string
    {
        $inspector = $this->service('mi_test.scheduler.inspector');
        \assert($inspector instanceof \Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector);
        foreach ($inspector->schedule('mi_trigger')->tasks as $task) {
            if ($condition($task)) {
                return $task->id;
            }
        }
        self::fail('no matching task');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queue(string $queue): array
    {
        $connection = $this->businessConnection();
        if (!$connection->createSchemaManager()->tablesExist(['messenger_messages'])) {
            return [];
        }

        return array_values($connection->fetchAllAssociative('SELECT * FROM messenger_messages WHERE queue_name = ? ORDER BY id', [$queue]));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(string $transport, array $row): Envelope
    {
        $object = $this->service('messenger.transport.'.$transport);
        \assert($object instanceof ListableReceiverInterface);
        $envelope = $object->find((string) self::s($row, 'id'));
        self::assertNotNull($envelope);

        return $envelope;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function message(array $row): ScheduledMessage
    {
        $message = $this->decode('async', $row)->getMessage();
        \assert($message instanceof ScheduledMessage);

        return $message;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditsWith(string $reason): array
    {
        $connection = $this->journalConnection();

        return array_values(array_filter($connection->fetchAllAssociative('SELECT * FROM messenger_audit'), static fn (array $row): bool => str_contains((string) self::s($row, 'details'), $reason)));
    }

    private function context(ActionSource $source = ActionSource::Backend): ActionContext
    {
        return new ActionContext('admin', $source, 'test');
    }
}
