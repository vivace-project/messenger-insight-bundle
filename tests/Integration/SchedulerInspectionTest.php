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
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics;
use Vivace\MessengerInsightBundle\Scheduling\NextRuns;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleView;
use Vivace\MessengerInsightBundle\Scheduling\TaskView;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler\SchedulerProbe;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;
use Vivace\MessengerInsightBundle\Transport\Capability;

/**
 * Scheduler integration, discovery and inspection: registered schedules and receivers, effective task ids with
 * source, ambiguity, next regular dates on isolated trigger copies, no message factory or dynamic provider called,
 * optional integration, orphan pauses and the scheduler diagnostics.
 *
 * Proves [test-plan/TM-57, TM-61, TM-62]
 */
#[Group('scheduler')]
final class SchedulerInspectionTest extends InsightTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SchedulerProbe::reset();
    }

    public function testSchedulesTasksAndIdsWithoutCallingFactories(): void
    {
        $this->bootApp();
        $inspector = $this->inspector();
        self::assertSame(['mi_attr', 'mi_dup', 'mi_main', 'mi_mh', 'mi_run', 'mi_trigger'], $inspector->scheduleNames());
        $main = $inspector->schedule('mi_main');
        self::assertSame(ScheduleView::RESOLVED, $main->status);
        self::assertSame('scheduler_mi_main', $main->receiver, 'the native scheduler receiver of the schedule');
        self::assertSame(1, SchedulerProbe::$getSchedule['mi_main'] ?? 0, 'getSchedule() once per inspection (documented)');
        self::assertSame(0, SchedulerProbe::$factoryCalls, 'no dynamic message provider called');
        self::assertSame(0, SchedulerProbe::$callbackTriggerCalls, 'no callback trigger called');

        $cron = $main->task('report.daily');
        self::assertNotNull($cron, 'explicit id before the native one');
        self::assertSame(['explicit', false, 'static'], [$cron->idSource, $cron->ambiguous, $cron->provider]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $cron->nativeId, 'native id kept for reference');
        self::assertSame([NextRuns::COMPUTED, 5], [$cron->nextRunsState, \count($cron->nextRuns)]);

        $noAnchor = array_values(array_filter($main->tasks, static fn (TaskView $t): bool => 'periodic_without_anchor' === $t->nextRunsReason));
        self::assertCount(1, $noAnchor, 'a periodical trigger without anchor is unknown, not invented');
        self::assertSame(NextRuns::UNKNOWN, $noAnchor[0]->nextRunsState);
        $callback = array_values(array_filter($main->tasks, static fn (TaskView $t): bool => str_contains($t->trigger, 'daily callback')));
        self::assertSame([NextRuns::UNKNOWN, 'unsupported_trigger'], [$callback[0]->nextRunsState, $callback[0]->nextRunsReason]);
        $zurich = array_values(array_filter($main->tasks, static fn (TaskView $t): bool => 'Europe/Zurich' === $t->timezone));
        self::assertSame([NextRuns::COMPUTED_WITHOUT_JITTER, 30], [$zurich[0]->nextRunsState, $zurich[0]->jitterSeconds], 'jitter as a span');
        self::assertSame('02:30', $zurich[0]->nextRuns[0]->format('H:i'), 'dates in the time zone of the trigger');
        $dynamic = array_values(array_filter($main->tasks, static fn (TaskView $t): bool => $t->isDynamic()));
        self::assertCount(1, $dynamic);
        self::assertSame([], $dynamic[0]->messageClasses, 'a dynamic provider is not inspectable');
        $redispatch = array_values(array_filter($main->tasks, static fn (TaskView $t): bool => [] !== $t->transports));
        self::assertSame(['async_b'], $redispatch[0]->transports, 'explicit task transports of a static definition');
        $invalid = array_values(array_filter($main->tasks, static fn (TaskView $t): bool => $t->explicitIdInvalid));
        self::assertCount(1, $invalid, 'an invalid explicit id is reported');
        self::assertSame('native', $invalid[0]->idSource, 'and the native id applies');

        $attr = $inspector->schedule('mi_attr');
        $ids = array_map(static fn (TaskView $t): string => $t->id, $attr->tasks);
        self::assertContains('attr.cleanup', $ids, 'explicit id through native attribute stamps');
        self::assertContains(ServiceCallMessage::class, $attr->tasks[0]->messageClasses, 'native ServiceCallMessage tasks');
    }

    public function testDuplicateExplicitIdsAreAmbiguousAndRefusedForTaskActions(): void
    {
        $this->bootApp();
        $dup = $this->inspector()->schedule('mi_dup');
        $ambiguous = array_values(array_filter($dup->tasks, static fn (TaskView $t): bool => $t->ambiguous));
        self::assertCount(2, $ambiguous, 'both tasks with the same explicit id');
        self::assertSame('ambiguous_task', $this->inspector()->resolveTask('mi_dup', 'same')['status']);
        self::assertSame('resolved', $this->inspector()->resolveTask('mi_dup', 'unique')['status']);
        self::assertSame('unknown_task', $this->inspector()->resolveTask('mi_dup', 'nope')['status']);
        self::assertSame('unknown_schedule', $this->inspector()->resolveTask('nope', 'x')['status']);
        self::assertSame(ScheduleView::NOT_REGISTERED, $this->inspector()->schedule('nope')->status);
    }

    public function testTheIntegrationIsOptional(): void
    {
        $this->bootApp(['insight' => ['scheduler' => ['enabled' => false]]]);
        self::assertFalse($this->container()->has('mi_test.scheduler.inspector'), 'scheduler.enabled: false');
        self::assertFalse($this->container()->has('mi_test.scheduler.pause_manager'));
        self::assertTrue($this->container()->has('messenger.transport.scheduler_mi_main'), 'the native scheduler stays unchanged');
        $this->bootApp(['insight' => ['enabled' => false], 'no_schema' => true]);
        self::assertFalse($this->container()->has('mi_test.scheduler.inspector'), 'kill switch');
        // package installed, native scheduler switched off: "auto" removes the integration, the diagnostics say why
        $this->bootApp(['extensions' => ['scheduler' => ['enabled' => false]]]);
        self::assertFalse($this->container()->has('mi_test.scheduler.inspector'), 'no active native scheduler');
        self::assertSame(['status' => 'inactive'], $this->schedulerDiagnostics());
        try {
            $this->bootApp(['insight' => ['scheduler' => ['enabled' => true]], 'extensions' => ['scheduler' => ['enabled' => false]]]);
            self::fail('scheduler.enabled: true without an active native scheduler fails the build');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('requires an active native scheduler', $e->getMessage());
        }
    }

    public function testDiagnosticsReportCapabilitiesRefusalsAndLimitsWithoutCallingFactories(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['trigger' => ['excluded_tasks' => ['mi_trigger:excluded', 'mi_trigger:deadbeef', 'gone:task', 'mi_dup'], 'allow_transport_override' => true, 'allowed_transports' => ['async_b', 'sync', 'nope']]]]]);
        $report = $this->schedulerDiagnostics();
        self::assertSame('available', $report['status']);
        self::assertSame(['mi_trigger:deadbeef', 'gone:task'], $report['unmatched_exclusions'], 'exclusions that exclude nothing (e.g. a stale native id)');
        self::assertSame(0, SchedulerProbe::$factoryCalls, 'no dynamic message provider called');
        self::assertSame(0, SchedulerProbe::$callbackTriggerCalls, 'no callback trigger called');
        $schedules = self::arr($report['schedules']);
        $dup = self::arr($schedules['mi_dup']);
        self::assertSame(['same'], $dup['ambiguous_tasks']);
        $main = self::arr($schedules['mi_main']);
        self::assertSame([ScheduleView::RESOLVED, 'scheduler_mi_main'], [$main['status'], $main['receiver']]);
        self::assertCount(1, self::arr($main['dynamic_tasks']));
        self::assertCount(1, self::arr($main['invalid_explicit_ids']));
        $reasons = array_column(self::arr($main['tasks']), 'next_runs_reason');
        self::assertContains('periodic_without_anchor', $reasons, 'next dates that cannot be determined reliably');
        self::assertContains('unsupported_trigger', $reasons);
        self::assertContains(NextRuns::COMPUTED_WITHOUT_JITTER, array_column(self::arr($main['tasks']), 'next_runs'));
        $trigger = [];
        foreach (self::arr(self::arr($schedules['mi_trigger'])['tasks']) as $task) {
            $task = self::arr($task);
            $key = 'dynamic' === $task['provider'] ? 'dynamic provider' : $task['id'];
            $trigger[] = [$key, self::arr($task['trigger_capability'])['reason']];
        }
        self::assertContains(['excluded', 'task_excluded'], $trigger, 'refusal reasons per task');
        self::assertContains(['dynamic provider', 'dynamic_provider_not_allowed'], $trigger);
        self::assertContains(['one', null], $trigger, 'no refusal reason: the routing is checked by the trigger itself');
        self::assertSame('ambiguous_task', self::arr(self::arr(self::arr($dup['tasks'])[0])['trigger_capability'])['reason']);

        $pause = self::arr($report['pause']);
        self::assertSame([Capability::SUPPORTED, ['readable' => true, 'error_class' => null], 5, 'allow'], [$pause['capability'], $pause['store'], $pause['cache_ttl'], $pause['initial_failure_strategy']]);
        $triggerReport = self::arr($report['trigger']);
        self::assertSame([Capability::SUPPORTED, 100, 'async'], [$triggerReport['capability'], $triggerReport['max_messages'], $triggerReport['default_transport']]);
        self::assertSame([
            'async' => ['allowed' => true, 'reason' => 'allowed'],
            'async_b' => ['allowed' => true, 'reason' => 'allowed'],
            'sync' => ['allowed' => false, 'reason' => 'sync_sender'],
            'nope' => ['allowed' => false, 'reason' => 'unknown_transport'],
        ], $triggerReport['transports'], 'sender suitability of the fallback and the allowed override transports');
        self::assertTrue(self::arr($report['locks'])['usable']);
        self::assertContains('pause_acts_only_in_the_original_scheduler_step', self::arr($report['observation_limits']));

        // a pause store outage is reported, the inspection alone would just show no pauses
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]] + self::faultJournal());
        AuditFaultConnection::$failPause = true;
        try {
            $pause = self::arr($this->schedulerDiagnostics()['pause']);
        } finally {
            AuditFaultConnection::$failPause = false;
        }
        self::assertFalse(self::arr($pause['store'])['readable']);
        self::assertFalse($pause['state_known'], 'the pause state is unknown, not "no pause"');

        $this->bootApp(['insight' => ['scheduler' => ['enabled' => false]]]);
        self::assertSame(['status' => 'disabled'], $this->schedulerDiagnostics());
    }

    public function testSchedulerTransportsCarryNoStampPolicy(): void
    {
        $this->bootApp(['insight' => ['transports' => ['stamp_mode' => 'none']]]);
        \assert(null !== $this->kernel);
        $effective = $this->kernel->getContainer()->getParameter('vivace_messenger_insight.transports.effective');
        self::assertIsArray($effective);
        self::assertSame([], array_values(array_filter(array_keys($effective), static fn (int|string $name): bool => str_starts_with((string) $name, 'scheduler_'))), 'a scheduler transport serializes nothing');
        self::assertSame('none', \is_array($effective['async'] ?? null) ? $effective['async']['stamp_mode'] ?? null : null);

        try {
            $this->bootApp(['insight' => ['transports' => ['overrides' => ['scheduler_mi_main' => ['stamp_mode' => 'interop']]]]]);
            self::fail('an override for a scheduler transport is refused');
        } catch (InvalidConfigurationException $e) {
            self::assertStringContainsString('"scheduler_mi_main" is a scheduler transport', $e->getMessage());
        }
    }

    /**
     * @return array<mixed>
     */
    private function schedulerDiagnostics(): array
    {
        $diagnostics = $this->service('vivace_messenger_insight.integration_diagnostics');
        \assert($diagnostics instanceof IntegrationDiagnostics);

        return self::arr($diagnostics->report()['scheduler'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private static function arr(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private function inspector(): ScheduleInspector
    {
        $inspector = $this->service('mi_test.scheduler.inspector');
        \assert($inspector instanceof ScheduleInspector);

        return $inspector;
    }
}
