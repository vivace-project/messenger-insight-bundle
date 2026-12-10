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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Audit\AuditEntry;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeSecondType;
use Vivace\MessengerInsightBundle\Journal\Execution;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Scheduling\SchedulePause;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage;

/**
 * ORM read model of the three tables: DBAL-written rows hydrate with enums, UUIDs,
 * UTC millisecond times, the second-precise resume_at and JSON; the entities are read-only in the ORM.
 *
 * Proves [test-plan/TM-16]
 */
final class ReadModelTest extends InsightTestCase
{
    public function testExecutionRowHydrates(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new CaptureMessage('rm-1', 'x', ['k' => 'v']));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $execution = $em->getRepository(Execution::class)->findOneBy(['executionId' => Uuid::fromString((string) self::s($row, 'execution_id'))]);
        self::assertInstanceOf(Execution::class, $execution);
        self::assertTrue($em->getClassMetadata(Execution::class)->isReadOnly);
        self::assertSame(Outcome::Handled, $execution->getOutcome());
        self::assertSame(ExecutionMode::Async, $execution->getExecutionMode());
        self::assertSame((string) self::s($row, 'trace_id'), $execution->getTraceId()->toRfc4122());
        self::assertSame(1, $execution->getAttempt());
        self::assertSame('UTC', $execution->getFinishedAt()->getTimezone()->getName());
        self::assertSame(substr((string) self::s($row, 'finished_at'), -3), $execution->getFinishedAt()->format('v'), 'milliseconds survive the round trip');
        self::assertSame(['order', 'order:export'], $execution->getTags());
        self::assertSame('|order|order:export|', $execution->getTagPath());
        self::assertSame('Order rm-1', $execution->getLabel());
        self::assertSameJson(['id' => 'rm-1', 'secret' => '***', 'data' => ['k' => 'v']], $execution->getPayload());
        self::assertCount(1, $execution->getHandlers());
        self::assertSame('async', $execution->getTransport());
        self::assertSame('messenger.bus.default', $execution->getBus());
        self::assertNotNull($execution->getWorkerId());
        self::assertNotNull($execution->getWorker());
        self::assertNotNull($execution->getReceivedAt());
        self::assertNotNull($execution->getStartedAt());
        self::assertNotNull($execution->getDispatchedAt());
        self::assertNotNull($execution->getQueuedAt());
        self::assertNotNull($execution->getAvailableAt());
        self::assertNotNull($execution->getRunMs());
        self::assertNotNull($execution->getMemoryPeak());
        self::assertNotNull($execution->getWaitMs());
        self::assertNotNull($execution->getQueueLatencyMs());
        self::assertSame('test-1.0', $execution->getApplicationVersion());
        self::assertGreaterThan(0, $execution->getId());
        self::assertNull($execution->getMessageId(), 'native identity stamps are not enabled by Insight');
        self::assertNull($execution->getCorrelationId());
        self::assertNull($execution->getCausationId());
        self::assertNull($execution->getSkipReason());
        self::assertNull($execution->getErrorClass());
        self::assertNull($execution->getErrorMessage());
        self::assertNull($execution->getErrorDetails());
        self::assertSame(0, $execution->getRedeliveryCount() ?? 0);
        self::assertNull($execution->getScheduleRunId());
        self::assertNull($execution->getScheduleName());
        self::assertNull($execution->getScheduleTaskId());
        self::assertNull($execution->getScheduleTriggeredAt());
        self::assertFalse($execution->isScheduleManual());
        self::assertSame(CaptureMessage::class, $execution->getMessageClass());
    }

    public function testPauseAndAuditRowsHydrate(): void
    {
        $this->bootApp();
        $journal = $this->journalConnection();
        $pausedAt = new \DateTimeImmutable('2026-12-01 10:00:00.250', new \DateTimeZone('UTC'));
        $journal->insert('messenger_schedule_pause', ['schedule_name' => 'default', 'task_id' => 'report', 'scope_key' => 'task:["default","report"]', 'paused_at' => $pausedAt, 'paused_by' => 'tester', 'reason' => 'maintenance', 'resume_at' => new \DateTimeImmutable('2026-12-01 12:00:00.400', new \DateTimeZone('Europe/Zurich')), 'skipped_count' => 3_000_000_000, 'last_skipped_at' => null], ['paused_at' => UtcDateTimeMsType::NAME, 'resume_at' => UtcDateTimeSecondType::NAME, 'skipped_count' => Types::BIGINT]);
        $actionId = Uuid::v7();
        $journal->insert('messenger_audit', ['action_id' => $actionId, 'action' => 'retry', 'actor_identifier' => 'tester', 'source' => 'cli', 'target_type' => 'execution', 'target_identifier' => '42', 'trace_id' => null, 'status' => 'pending', 'created_at' => $pausedAt, 'finished_at' => null, 'details' => ['requested' => 1]], ['action_id' => 'uuid', 'created_at' => UtcDateTimeMsType::NAME, 'details' => Types::JSON]);
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $pause = $em->getRepository(SchedulePause::class)->findOneBy(['scopeKey' => 'task:["default","report"]']);
        self::assertInstanceOf(SchedulePause::class, $pause);
        self::assertSame('2026-12-01 11:00:01', $pause->getResumeAt()?->format('Y-m-d H:i:s'), 'UTC, fraction rounded up to the next second');
        self::assertSame('250', $pause->getPausedAt()->format('v'), 'pause time with milliseconds');
        self::assertSame(3_000_000_000, $pause->getSkippedCount());
        self::assertSame(['default', 'report', 'tester', 'maintenance'], [$pause->getScheduleName(), $pause->getTaskId(), $pause->getPausedBy(), $pause->getReason()]);
        self::assertNull($pause->getLastSkippedAt());
        self::assertGreaterThan(0, $pause->getId());
        $audit = $em->getRepository(AuditEntry::class)->findOneBy(['actionId' => $actionId]);
        self::assertInstanceOf(AuditEntry::class, $audit);
        self::assertSame(['retry', 'tester', 'cli', 'execution', '42', 'pending'], [$audit->getAction(), $audit->getActorIdentifier(), $audit->getSource(), $audit->getTargetType(), $audit->getTargetIdentifier(), $audit->getStatus()]);
        self::assertSame('250', $audit->getCreatedAt()->format('v'));
        self::assertNull($audit->getFinishedAt());
        self::assertNull($audit->getTraceId());
        self::assertSame(['requested' => 1], $audit->getDetails());
        self::assertTrue($audit->getActionId()->equals($actionId));
        self::assertGreaterThan(0, $audit->getId());
    }
}
