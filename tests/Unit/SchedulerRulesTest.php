<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Command\ScheduleCommandSupport;
use Vivace\MessengerInsightBundle\DependencyInjection\SchedulerIntegrationPass;
use Vivace\MessengerInsightBundle\Scheduling\NextRuns;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider;
use Vivace\MessengerInsightBundle\Scheduling\TaskIds;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;

/**
 * Scheduler rules without a container: task id validation and precedence, run stamp contract and tags, scope key
 * and resume_at rounding, next dates (DST, anchor, jitter, isolation), run aggregation order, CLI durations and the
 * optional integration pass.
 *
 * Proves [test-plan/TM-53, TM-55, TM-57, TM-60, TM-61, TM-62]
 */
#[Group('scheduler')]
final class SchedulerRulesTest extends TestCase
{
    public function testTaskIdsAreValidatedAndExplicitIdsTakePrecedence(): void
    {
        foreach (['a', 'report.daily', 'A-1:b_2', str_repeat('x', 255)] as $id) {
            self::assertTrue(TaskIds::isValidExplicit($id), $id);
        }
        foreach (['', '-a', '.a', 'a b', "a\n", str_repeat('x', 256), 'ä'] as $id) {
            self::assertFalse(TaskIds::isValidExplicit($id), json_encode($id) ?: '?');
        }
        $task = static function (object ...$messages): array {
            $recurring = RecurringMessage::cron('0 4 * * *', new StaticMessageProvider($messages, 'static'));

            return TaskIds::ofTask($recurring, new MessageContext('s', $recurring->getId(), $recurring->getTrigger(), new \DateTimeImmutable()));
        };
        $stamped = static fn (string $id): Envelope => new Envelope(new \stdClass(), [new ScheduleTaskIdStamp($id)]);
        self::assertSame(['report.daily', 'explicit', false, false], array_values($task($stamped('report.daily'))));
        self::assertSame(['report.daily', 'explicit', false, false], array_values($task($stamped('report.daily'), new \stdClass())), 'one distinct explicit id names the task, for every message of it');
        self::assertSame(['native', true], [$task($stamped('a'), $stamped('b'))['source'], $task($stamped('a'), $stamped('b'))['contradictory']], 'contradictory explicit ids: the native id');
        self::assertSame(['native', true], [$task($stamped('-invalid'))['source'], $task($stamped('-invalid'))['invalid']], 'an invalid explicit id is ignored and reported');
        $dynamic = RecurringMessage::cron('0 4 * * *', new CallbackMessageProvider(static fn (): array => [new Envelope(new \stdClass(), [new ScheduleTaskIdStamp('foo')])], 'dynamic'));
        $identity = TaskIds::ofTask($dynamic, new MessageContext('s', $dynamic->getId(), $dynamic->getTrigger(), new \DateTimeImmutable()));
        self::assertSame([$dynamic->getId(), 'native'], [$identity['id'], $identity['source']], 'an id created inside a dynamic provider is no known task identity (and the provider is not called)');
        self::assertSame([null, true], TaskIds::explicit(new Envelope(new \stdClass(), [new ScheduleTaskIdStamp('-invalid')])));
        self::assertTrue(TaskIds::isValidScheduleName('default'));
        self::assertFalse(TaskIds::isValidScheduleName("a\0b"));
        self::assertFalse(TaskIds::isValidScheduleName(str_repeat('s', 129)));
    }

    public function testTheRunStampContract(): void
    {
        $run = new ScheduleRunStamp(Uuid::v7()->toRfc4122(), 'main', 'Report.Daily', 1_700_000_000_000, true, ScheduleRunStamp::SOURCE_EXPLICIT);
        $copy = unserialize(serialize($run));
        self::assertEquals($run, $copy);
        self::assertTrue($copy instanceof ScheduleRunStamp && $copy->isValid());
        self::assertSame(['schedule', 'schedule:main', 'schedule:main:Report.Daily', 'manual'], $run->tags(), 'normalized later by the tag rules');
        self::assertSame(['schedule', 'schedule:main', 'schedule:main:abc'], (new ScheduleRunStamp(Uuid::v7()->toRfc4122(), 'main', 'abc', 1, false))->tags());
        self::assertFalse((new ScheduleRunStamp('not-a-uuid', 'main', 'abc', 1_700_000_000_000))->isValid());
        self::assertFalse((new ScheduleRunStamp(Uuid::v7()->toRfc4122(), 'main', '-bad', 1_700_000_000_000, false, ScheduleRunStamp::SOURCE_EXPLICIT))->isValid());
        $damaged = (new \ReflectionClass(ScheduleRunStamp::class))->newInstanceWithoutConstructor();
        $damaged->__unserialize(['run_id' => 5, 'schedule' => ['x'], 'task' => null, 'triggered_at' => 'now', 'manual' => 'yes', 'unknown' => 1]);
        self::assertFalse($damaged->isValid(), 'defensive decoding: unknown or damaged fields never form a valid run');
        self::assertFalse($damaged->manual);
    }

    public function testScopeKeysAndRoundedResumeTimes(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', PauseStore::scopeKey('main', null));
        self::assertNotSame(PauseStore::scopeKey('main', null), PauseStore::scopeKey('main', 'main'), 'schedule and task scopes never collide');
        self::assertNotSame(PauseStore::scopeKey('a:b', 'c'), PauseStore::scopeKey('a', 'b:c'), 'canonical encoding, no separator ambiguity');
        self::assertSame(PauseStore::scopeKey('main', str_repeat('t', 255)), PauseStore::scopeKey('main', str_repeat('t', 255)), 'fixed length for the longest ids');
        self::assertSame('2026-12-03 10:00:01', PauseStore::roundUp(new \DateTimeImmutable('2026-12-03 10:00:00.001', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), 'rounded up');
        self::assertSame('2026-12-03 10:00:00', PauseStore::roundUp(new \DateTimeImmutable('2026-12-03 10:00:00.000', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-03 09:00:01 UTC', PauseStore::roundUp(new \DateTimeImmutable('2026-12-03 10:00:00.5', new \DateTimeZone('Europe/Zurich')))->format('Y-m-d H:i:s T'), 'stored in UTC');
    }

    public function testNextRunsUseTheNativeTriggerOnAnIsolatedCopy(): void
    {
        // native DST double date: 02:30 Europe/Zurich does not exist in spring and is shown natively
        $cron = CronExpressionTrigger::fromSpec('30 2 * * *', null, 'Europe/Zurich');
        $runs = NextRuns::compute($cron, new \DateTimeImmutable('2026-03-27 12:00:00', new \DateTimeZone('UTC')), 4);
        self::assertSame(NextRuns::COMPUTED, $runs['state']);
        self::assertSame(['2026-03-28T02:30:00+01:00', '2026-03-29T03:30:00+02:00', '2026-03-30T02:30:00+02:00', '2026-03-31T02:30:00+02:00'], array_map(static fn (\DateTimeImmutable $d): string => $d->format(\DATE_ATOM), $runs['dates']), 'native replacement date with offset');
        self::assertSame('Europe/Zurich', NextRuns::timezone($cron));

        $anchored = new PeriodicalTrigger(3600, '2026-01-01T00:00:00+00:00');
        self::assertSame(['2026-12-03T11:00:00+00:00', '2026-12-03T12:00:00+00:00'], array_map(static fn (\DateTimeImmutable $d): string => $d->format(\DATE_ATOM), NextRuns::compute($anchored, new \DateTimeImmutable('2026-12-03 10:30:00', new \DateTimeZone('UTC')), 2)['dates']));
        $free = new PeriodicalTrigger(600);
        self::assertSame([NextRuns::UNKNOWN, 'periodic_without_anchor'], [NextRuns::compute($free, new \DateTimeImmutable(), 5)['state'], NextRuns::compute($free, new \DateTimeImmutable(), 5)['reason']]);
        $probe = new \ReflectionProperty(PeriodicalTrigger::class, 'from');
        self::assertNull($probe->getValue($free), 'the trigger of the worker stays untouched (no anchor set)');
        $jitter = NextRuns::compute(new JitterTrigger($anchored, 30), new \DateTimeImmutable('2026-12-03 10:30:00', new \DateTimeZone('UTC')), 1);
        self::assertSame([NextRuns::COMPUTED_WITHOUT_JITTER, 30, '2026-12-03T11:00:00+00:00'], [$jitter['state'], $jitter['jitter_seconds'], $jitter['dates'][0]->format(\DATE_ATOM)], 'jitter as a span, never a random date');
    }

    public function testTheRunAggregationOrder(): void
    {
        self::assertSame('retrying', ScheduleHistoryProvider::aggregate(['handled', 'retrying', 'unknown']));
        self::assertSame('unknown', ScheduleHistoryProvider::aggregate(['handled', 'unknown', 'failed']));
        self::assertSame('failed', ScheduleHistoryProvider::aggregate(['failed', 'failed']));
        self::assertSame('partial', ScheduleHistoryProvider::aggregate(['failed', 'handled']));
        self::assertSame('partial', ScheduleHistoryProvider::aggregate(['failed', 'skipped']));
        self::assertSame('handled', ScheduleHistoryProvider::aggregate(['handled', 'skipped']));
        self::assertSame('skipped', ScheduleHistoryProvider::aggregate(['skipped']));
        self::assertSame('unknown', ScheduleHistoryProvider::aggregate([]), 'nothing assignable');
    }

    public function testCliDurations(): void
    {
        self::assertSame([15, 300, 7200, 1_209_600, 1_209_600, 7_776_000], array_map(ScheduleCommandSupport::duration(...), ['15s', '5min', '2h', '14d', '2w', '3m']));
        self::assertNull(ScheduleCommandSupport::duration('5m10s'));
        self::assertNull(ScheduleCommandSupport::duration('5 min'));
        self::assertNull(ScheduleCommandSupport::until('tomorrow-ish nonsense'));
        self::assertSame('2026-12-24T18:00:00+00:00', ScheduleCommandSupport::until('2026-12-24T18:00:00Z')?->format(\DATE_ATOM));
    }

    public function testTheIntegrationPassMapsReceiverAliasesAndServiceIdsByTheDsnHost(): void
    {
        $container = new ContainerBuilder();
        foreach (['scheduler.messenger_transport_factory', 'messenger.transport_factory', 'vivace_messenger_insight.scheduler.receivers', 'vivace_messenger_insight.scheduler.task_ids', 'vivace_messenger_insight.scheduler.inspector'] as $id) {
            $container->register($id, \stdClass::class)->setArguments([null, null]);
        }
        $container->register('messenger.transport.scheduler_mi', \stdClass::class)->setArguments(['schedule://mi?x=1'])->addTag('messenger.receiver', ['alias' => 'scheduler_mi']);
        $container->register('messenger.transport.async', \stdClass::class)->setArguments(['doctrine://default'])->addTag('messenger.receiver', ['alias' => 'async']);
        (new SchedulerIntegrationPass())->process($container);
        self::assertSame(['scheduler_mi' => 'mi', 'messenger.transport.scheduler_mi' => 'mi'], $container->getDefinition('vivace_messenger_insight.scheduler.receivers')->getArgument(0), 'alias first, service id too; the schedule is the DSN host');
    }

    public function testTheIntegrationPassRemovesOrRefusesWithoutAnActiveNativeScheduler(): void
    {
        $auto = new ContainerBuilder();
        $auto->setParameter('vivace_messenger_insight.scheduler.enabled', 'auto');
        $auto->register('vivace_messenger_insight.scheduler.inspector', \stdClass::class);
        $auto->register('vivace_messenger_insight.scheduler.pause_store', \stdClass::class);
        $auto->setAlias('App\\Inspector', 'vivace_messenger_insight.scheduler.inspector');
        (new SchedulerIntegrationPass())->process($auto);
        self::assertFalse($auto->has('vivace_messenger_insight.scheduler.inspector'), 'auto without an active native scheduler');
        self::assertFalse($auto->has('vivace_messenger_insight.scheduler.pause_store'));
        self::assertFalse($auto->has('App\\Inspector'));

        $true = new ContainerBuilder();
        $true->setParameter('vivace_messenger_insight.scheduler.enabled', true);
        $true->register('vivace_messenger_insight.scheduler.inspector', \stdClass::class);
        $this->expectException(InvalidConfigurationException::class);
        (new SchedulerIntegrationPass())->process($true);
    }
}
