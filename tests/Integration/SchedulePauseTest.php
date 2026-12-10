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
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\SchedulePausedEvent;
use Vivace\MessengerInsightBundle\Event\ScheduleResumedEvent;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ActionEventProbe;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Pause and resume: scopes, generations and conditional counters, rounded resume_at, audit-first, pause store
 * outage strategies, events with listener isolation and the same rules for every source.
 *
 * Proves [test-plan/TM-53, TM-54, TM-109]
 */
#[Group('scheduler')]
final class SchedulePauseTest extends InsightTestCase
{
    protected function tearDown(): void
    {
        AuditFaultConnection::reset();
        ActionEventProbe::reset();
        parent::tearDown();
    }

    public function testGenerationsCountersAndRounding(): void
    {
        $this->boot();
        $resumeAt = Time::now()->modify('+1500 milliseconds');
        $paused = $this->manager()->pause('mi_run', 'direct', $this->context(), $resumeAt);
        self::assertSame([ActionStatus::Success, 'paused', 'created', 'success'], [$paused->status, $paused->reason, $paused->details['change'] ?? null, $paused->auditStatus]);
        $row = $this->store()->find('mi_run', 'direct');
        self::assertNotNull($row);
        self::assertSame('000000', $row->resumeAt?->format('u'), 'resume_at to the second');
        self::assertGreaterThan($resumeAt, $row->resumeAt, 'fractions rounded up, never truncated');

        $first = $this->store()->decide('mi_run', 'direct');
        self::assertSame([true, PauseStore::scopeKey('mi_run', 'direct')], [$first->paused, $first->scopeKey]);
        self::assertTrue($this->store()->recordSkip($first));
        $extended = $this->manager()->pause('mi_run', 'direct', new ActionContext('admin', ActionSource::Backend, 'longer'), $row->resumeAt->modify('+1 second'));
        self::assertSame('updated', $extended->details['change'] ?? null, 'an active pause is updated');
        $kept = $this->store()->find('mi_run', 'direct');
        self::assertSame([1, $row->pausedAt->format('Uv')], [$kept?->skippedCount, $kept?->pausedAt->format('Uv')], 'start and counters kept');

        // expiry is evaluated on read, without a timer
        while (Time::now() < $kept?->resumeAt) {
            usleep(100_000);
        }
        self::assertFalse($this->store()->decide('mi_run', 'direct')->paused, 'expired: inactive');
        self::assertNotNull($this->store()->find('mi_run', 'direct'), 'the row stays until resume');
        $renewed = $this->manager()->pause('mi_run', 'direct', $this->context());
        self::assertSame('renewed', $renewed->details['change'] ?? null, 'new generation after expiry');
        $new = $this->store()->find('mi_run', 'direct');
        self::assertSame(0, $new?->skippedCount, 'counters reset');
        self::assertGreaterThan($row->pausedAt, $new->pausedAt, 'new pause start');
        self::assertFalse($this->store()->recordSkip($first), 'a stale observation of the old generation never counts');
        self::assertSame(0, $this->store()->find('mi_run', 'direct')?->skippedCount);

        self::assertSame('resume_at_not_in_future', $this->manager()->pause('mi_run', 'direct', $this->context(), Time::now()->modify('-1 second'))->reason);
    }

    public function testScopesAreIndependentAndResumeRemovesOnlyTheOwnScope(): void
    {
        $this->boot();
        $this->manager()->pause('mi_run', null, $this->context());
        $this->manager()->pause('mi_run', 'direct', $this->context());
        $relay = $this->store()->decide('mi_run', 'relay');
        self::assertSame([true, PauseStore::scopeKey('mi_run', null)], [$relay->paused, $relay->scopeKey], 'schedule pause applies to the other tasks');
        self::assertSame(PauseStore::scopeKey('mi_run', 'direct'), $this->store()->decide('mi_run', 'direct')->scopeKey, 'most specific active scope');
        self::assertSame(ActionStatus::Success, $this->manager()->resume('mi_run', null, $this->context())->status);
        self::assertFalse($this->store()->decide('mi_run', 'relay')->paused);
        self::assertTrue($this->store()->decide('mi_run', 'direct')->paused, 'a schedule resume keeps the task pause');
        self::assertSame(ActionStatus::Success, $this->manager()->resume('mi_run', 'direct', $this->context())->status);
        $again = $this->manager()->resume('mi_run', 'direct', $this->context());
        self::assertSame([ActionStatus::NotFound, 'not_paused'], [$again->status, $again->reason]);
        self::assertSame('ambiguous_task', $this->manager()->pause('mi_dup', 'same', $this->context())->reason, 'no pause of an ambiguous task');
        self::assertSame('unknown_task', $this->manager()->pause('mi_run', 'nope', $this->context())->reason);
        self::assertSame('unknown_schedule', $this->manager()->pause('nope', null, $this->context())->reason);

        // resume --all: one audit entry for the batch
        $this->manager()->pause('mi_run', null, $this->context());
        $this->manager()->pause('mi_main', 'report.daily', $this->context());
        $all = $this->manager()->resumeAll($this->context(ActionSource::Cli));
        self::assertSame([ActionStatus::Success, ['success' => 2]], [$all->status, $all->details['counts'] ?? null]);
        self::assertSame([], $this->store()->all());
        $actions = array_column($this->audits(), 'action');
        self::assertSame(1, \count(array_keys($actions, 'batch_schedule_resume', true)));
    }

    public function testAuditFirstAndPersistenceFailures(): void
    {
        $server = getenv('MI_TEST_DATABASE_URL');
        $this->boot(extra: ['journal_url' => \is_string($server) && '' !== $server ? $server : 'sqlite:///%mi_test.state_dir%/journal.db', 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['wrapper_class' => AuditFaultConnection::class]]]]]]);
        AuditFaultConnection::$failInsert = true;
        $refused = $this->manager()->pause('mi_run', 'direct', $this->context());
        self::assertSame([ActionStatus::Failed, 'audit_unavailable', null], [$refused->status, $refused->reason, $refused->auditStatus]);
        AuditFaultConnection::$failInsert = false;
        self::assertNull($this->store()->find('mi_run', 'direct'), 'nothing paused without the initial audit entry');

        AuditFaultConnection::$failPause = true;
        $outage = $this->manager()->pause('mi_run', 'direct', $this->context());
        AuditFaultConnection::$failPause = false;
        self::assertSame([ActionStatus::Failed, 'pause_store_unavailable', 'failed'], [$outage->status, $outage->reason, $outage->auditStatus], 'never reported as successful');

        AuditFaultConnection::$failUpdate = true;
        $done = $this->manager()->pause('mi_run', 'direct', $this->context());
        AuditFaultConnection::$failUpdate = false;
        self::assertSame([ActionStatus::Success, 'pending'], [$done->status, $done->auditStatus], 'audit completion failed: transparently pending, not repeated');
        self::assertNotNull($this->store()->find('mi_run', 'direct'));
    }

    public function testLastKnownStateAndInitialStrategiesDuringAnOutage(): void
    {
        $server = getenv('MI_TEST_DATABASE_URL');
        $journal = ['journal_url' => \is_string($server) && '' !== $server ? $server : 'sqlite:///%mi_test.state_dir%/journal.db', 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['wrapper_class' => AuditFaultConnection::class]]]]]];
        $this->boot(['scheduler' => ['pause' => ['cache_ttl' => 0]]], extra: $journal);
        $this->manager()->pause('mi_run', 'direct', $this->context(), Time::now()->modify('+2 seconds'));
        self::assertSame('fresh', $this->store()->decide('mi_run', 'direct')->source);
        AuditFaultConnection::$failPause = true;
        $known = $this->store()->decide('mi_run', 'direct');
        self::assertSame([true, 'last_known'], [$known->paused, $known->source], 'the last known state applies');
        $resumeAt = $this->store()->decide('mi_run', 'direct');
        usleep(3_100_000);
        self::assertSame([false, 'last_known'], [$this->store()->decide('mi_run', 'direct')->paused, $this->store()->decide('mi_run', 'direct')->source], 'its expiry is evaluated during the outage');
        self::assertFalse($this->store()->recordSkip($resumeAt), 'no count without the store');

        $connection = $this->journalConnection();
        $fresh = new PauseStore($connection, 0, false);
        self::assertSame([false, 'initial_unknown'], [$fresh->decide('mi_run', 'direct')->paused, $fresh->decide('mi_run', 'direct')->source], 'initially unknown: fail-open by default');
        $closed = new PauseStore($connection, 0, true);
        self::assertSame([true, null], [$closed->decide('mi_run', 'direct')->paused, $closed->decide('mi_run', 'direct')->scopeKey], 'optional fail-closed, without a countable scope');
        AuditFaultConnection::$failPause = false;
        self::assertSame('fresh', $fresh->decide('mi_run', 'direct')->source, 'loaded freshly after the recovery');
    }

    public function testTheProcessCacheAgesOnTheMonotonicClock(): void
    {
        $this->boot();
        $this->manager()->pause('mi_run', 'direct', $this->context());
        $now = 1_000_000_000_000;
        $store = new PauseStore($this->journalConnection(), 5, false, null, null, static function () use (&$now): int {
            return $now;
        });
        self::assertSame('fresh', $store->decide('mi_run', 'direct')->source);
        $now += 4_999_999_999;
        self::assertSame('cache', $store->decide('mi_run', 'direct')->source, 'younger than 5 s on the monotonic clock');
        ++$now;
        self::assertSame('fresh', $store->decide('mi_run', 'direct')->source, 'expired after 5 s, whatever the system clock does');
        self::assertTrue($store->decide('mi_run', 'direct')->paused, 'the pause itself is evaluated in UTC as before');
    }

    public function testASkipInTheLastSecondBeforeResumeAtIsCounted(): void
    {
        $this->boot(['scheduler' => ['pause' => ['cache_ttl' => 0]]]);
        while ((int) Time::now()->format('v') > 400) {
            usleep(20_000); // at least 0.6 s until the rounded-up resume_at
        }
        $this->manager()->pause('mi_run', 'direct', $this->context(), Time::now()->modify('+1 millisecond'));
        $decision = $this->store()->decide('mi_run', 'direct');
        self::assertTrue($decision->paused);
        self::assertTrue($this->store()->recordSkip($decision), 'compared to the millisecond, like the decision');
        self::assertSame(1, $this->store()->find('mi_run', 'direct')->skippedCount ?? 0);
    }

    public function testResumeAllNeverReportsCompletenessBeyondItsLimit(): void
    {
        $this->boot();
        $connection = $this->journalConnection();
        $now = Time::now()->format('Y-m-d H:i:s.v');
        for ($i = 0; $i <= PauseManager::RESUME_ALL_LIMIT; ++$i) {
            $connection->insert(PauseStore::TABLE, ['scope_key' => PauseStore::scopeKey('gone', 't'.$i), 'schedule_name' => 'gone', 'task_id' => 't'.$i, 'paused_at' => $now, 'paused_by' => 'admin', 'skipped_count' => 0]);
        }
        $result = $this->manager()->resumeAll($this->context());
        self::assertSame([ActionStatus::Partial, 'limit_reached', true], [$result->status, $result->reason, $result->details['more_remaining'] ?? null], 'further pauses remain');
        self::assertCount(1, $this->store()->all(), 'exactly the pauses beyond the limit remain');
        self::assertSame([ActionStatus::Success, 'resumed_all'], [$this->manager()->resumeAll($this->context())->status, $this->manager()->resumeAll($this->context())->reason]);
    }

    public function testAnOpenBreakerKeepsTheSchedulerStepFromWaitingForTheDatabase(): void
    {
        $journal = self::faultJournal();
        $this->boot(['scheduler' => ['pause' => ['cache_ttl' => 0]], 'journal' => ['circuit_breaker' => ['failure_threshold' => 3, 'cooldown' => 1]]], extra: $journal);
        $this->manager()->pause('mi_run', 'direct', $this->context());
        $known = $this->store()->decide('mi_run', 'direct');
        AuditFaultConnection::$failPause = true;
        $decisions = [];
        for ($i = 0; $i < 10; ++$i) {
            $decisions[] = $this->store()->decide('mi_run', 'direct')->source;
        }
        self::assertSame(3, AuditFaultConnection::$pauseFailures, 'after three failures no further database attempt');
        self::assertSame(array_fill(0, 10, 'last_known'), $decisions, 'the last known state applies throughout');
        self::assertFalse($this->store()->recordSkip($known));
        self::assertSame(3, AuditFaultConnection::$pauseFailures, 'no skip write while the breaker is open');
        self::assertSame('open', $this->store()->readState('mi_run')['breaker']);
        AuditFaultConnection::$failPause = false;
        usleep(1_100_000);
        self::assertSame('fresh', $this->store()->decide('mi_run', 'direct')->source, 'one probe after the cooldown, then closed');
        self::assertTrue($this->store()->recordSkip($this->store()->decide('mi_run', 'direct')));
    }

    public function testEventsListenerIsolationAndTheSameRulesForEverySource(): void
    {
        $this->boot();
        ActionEventProbe::$fail = true;
        $result = $this->manager()->pause('mi_run', 'relay', $this->context(ActionSource::Api), Time::now()->modify('+1 hour'));
        self::assertSame([ActionStatus::Success, 'success'], [$result->status, $result->auditStatus], 'a failing listener changes neither the result nor the audit');
        $classes = array_map(get_class(...), ActionEventProbe::$events);
        self::assertSame([SchedulePausedEvent::class, AdministrativeActionCompletedEvent::class], $classes, 'the other listeners still received the events');
        $paused = ActionEventProbe::$events[0];
        \assert($paused instanceof SchedulePausedEvent);
        self::assertSame(['mi_run', 'relay', 'created', 'api'], [$paused->schedule, $paused->taskId, $paused->change, $paused->source->value]);
        ActionEventProbe::reset();
        $this->manager()->resume('mi_run', 'relay', $this->context(ActionSource::Cli));
        self::assertInstanceOf(ScheduleResumedEvent::class, ActionEventProbe::$events[0]);
        $reasons = [];
        foreach (ActionSource::cases() as $source) {
            $reasons[$source->value] = $this->manager()->pause('mi_dup', 'same', $this->context($source))->reason;
        }
        self::assertSame(['backend' => 'ambiguous_task', 'cli' => 'ambiguous_task', 'api' => 'ambiguous_task'], $reasons, 'no unprotected variant for any source');
    }

    /**
     * @param array<string, mixed> $insight
     * @param array<string, mixed> $extra
     */
    private function boot(array $insight = [], array $extra = []): void
    {
        $this->bootApp(['insight' => array_replace_recursive(['workers' => ['enabled' => false]], $insight)] + $extra);
        ActionEventProbe::reset();
    }

    private function manager(): PauseManager
    {
        $manager = $this->service('mi_test.scheduler.pause_manager');
        \assert($manager instanceof PauseManager);

        return $manager;
    }

    private function store(): PauseStore
    {
        $store = $this->service('mi_test.scheduler.pause_store');
        \assert($store instanceof PauseStore);

        return $store;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function audits(): array
    {
        return array_values($this->journalConnection()->fetchAllAssociative('SELECT * FROM messenger_audit ORDER BY id'));
    }

    private function context(ActionSource $source = ActionSource::Backend): ActionContext
    {
        return new ActionContext('admin', $source, 'test');
    }
}
