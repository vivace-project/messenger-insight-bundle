<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;

/**
 * Native outbox:
 * the storage in the outbox and the relay create no execution and no attempt; the queue time is the begin of the relay
 * into the business target transport, not the outbox storage; relay retries are no business attempts; business
 * retries go directly to the target; the policy of the target transport applies to the relay and its outbox.
 *
 * Proves [test-plan/TM-28, TM-32, TM-33]
 */
final class OutboxTest extends InsightTestCase
{
    public function testStorageAndRelayCreateNoExecutionAndTheQueueTimeIsTheRelay(): void
    {
        $this->outboxApp();
        $trace = Uuid::v7()->toRfc4122();
        $dispatchedAt = (int) floor(microtime(true) * 1000) - 5000;
        $this->bus()->dispatch(new Envelope(new PolicyMessage('o1'), [new TraceStamp($trace, $dispatchedAt)]));
        $stored = $this->rows('pol_outbox');
        self::assertCount(1, $stored);
        self::assertStringNotContainsString('EnqueueStamp', $stored[0], 'no queue time for the pure outbox storage');
        self::assertSame([], $this->rows('pol_target'));
        usleep(30_000);
        $beforeRelay = (int) floor(microtime(true) * 1000);
        $this->consume(['pol_target.outbox']); // relay
        self::assertSame([], $this->executions(), 'the relay is no execution');
        self::assertStringContainsString('EnqueueStamp', $this->rows('pol_target')[0], 'queue time set by the relay into the target');
        $this->consume(['pol_target']);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame([$trace, '1', 'handled'], [self::s($rows[0], 'trace_id'), self::s($rows[0], 'attempt'), self::s($rows[0], 'outcome')], 'trace kept, one business attempt');
        self::assertGreaterThanOrEqual($beforeRelay, self::ms($rows[0], 'queued_at'), 'queued_at = relay, not the outbox storage');
        self::assertSame($dispatchedAt, self::ms($rows[0], 'dispatched_at'), 'dispatched_at = original dispatch');
        self::assertNotNull(self::s($rows[0], 'wait_ms'));
        self::assertLessThan(5000, (int) self::s($rows[0], 'wait_ms'), 'the outbox time is not part of wait_ms');
    }

    public function testARelayRetryIsNoBusinessAttempt(): void
    {
        $this->outboxApp();
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('o2'), [new TraceStamp($trace, null)]));
        file_put_contents($this->stateDir().'/fault-relay', '1');
        $this->consume(['pol_target.outbox']); // relay fails: native retry of the relay
        self::assertSame([], $this->executions());
        $retry = $this->rows('pol_outbox');
        self::assertCount(1, $retry, 'relay retry stored in the outbox');
        self::assertStringNotContainsString('AttemptStamp', $retry[0], 'no business attempt for a relay retry');
        self::assertStringNotContainsString('EnqueueStamp', $retry[0], 'no queue time for a relay retry');
        unlink($this->stateDir().'/fault-relay');
        $this->consume(['pol_target.outbox']);
        $this->consume(['pol_target']);
        $rows = $this->executions();
        self::assertSame([[$trace, '1', 'handled']], array_map(static fn (array $r): array => [self::s($r, 'trace_id'), self::s($r, 'attempt'), self::s($r, 'outcome')], $rows));
    }

    public function testABusinessRetryGoesDirectlyToTheTargetAndCountsTheAttempt(): void
    {
        $this->outboxApp();
        $this->bus()->dispatch(new PolicyMessage('o3', failTimes: 1));
        $this->consume(['pol_target.outbox']);
        $this->consume(['pol_target']); // fails: native retry into the target, not through the outbox
        self::assertSame([], $this->rows('pol_outbox'));
        self::assertCount(1, $this->rows('pol_target'));
        $this->consume(['pol_target']);
        $rows = $this->executions();
        self::assertSame(['retrying', 'handled'], self::col($rows, 'outcome'));
        self::assertSame(['1', '2'], self::col($rows, 'attempt'));
        self::assertSame(self::s($rows[0], 'trace_id'), self::s($rows[1], 'trace_id'));
        // the retry's queue time is taken at the early worker failure event, i.e. after the first start and
        // before the first execution's finished_at is recorded
        self::assertGreaterThanOrEqual(self::ms($rows[0], 'started_at'), self::ms($rows[1], 'queued_at'), 'the retry has its own queue time');
    }

    public function testANoneTargetAppliesToTheRelayAndToItsDerivedOutbox(): void
    {
        $this->outboxApp(['pol_target' => ['stamp_mode' => 'none']]);
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('o4'), [new TraceStamp($trace, null)]));
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $this->rows('pol_outbox')[0], 'the derived outbox takes over none');
        $this->consume(['pol_target.outbox']);
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $this->rows('pol_target')[0], 'none also for the relay');
        $this->consume(['pol_target']);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertNotSame($trace, self::s($rows[0], 'trace_id'));
        \assert(null !== $this->kernel);
        $effective = $this->kernel->getContainer()->getParameter('vivace_messenger_insight.transports.effective');
        self::assertIsArray($effective);
        self::assertSame('none', \is_array($effective['pol_target.outbox'] ?? null) ? ($effective['pol_target.outbox']['stamp_mode'] ?? null) : null);
    }

    public function testAFanOutToAnOutboxTargetAndADirectTransport(): void
    {
        $this->outboxApp([], ['pol_target', 'pol_direct']);
        $this->bus()->dispatch(new PolicyMessage('o5'));
        self::assertCount(1, $this->rows('pol_outbox'));
        self::assertCount(1, $this->rows('pol_direct'));
        $this->consume(['pol_direct']);
        $this->consume(['pol_target.outbox']);
        $this->consume(['pol_target']);
        $rows = $this->executions();
        self::assertSame(['handled', 'handled'], self::col($rows, 'outcome'));
        self::assertSame(['pol_direct', 'pol_target'], self::col($rows, 'transport'));
        self::assertGreaterThanOrEqual(self::ms($rows[0], 'finished_at'), self::ms($rows[1], 'queued_at'), 'the target branch is queued by its relay');
    }

    /**
     * @param array<string, array<string, mixed>> $overrides
     * @param list<string>                        $routing
     */
    private function outboxApp(array $overrides = [], array $routing = ['pol_target']): void
    {
        $this->bootApp([
            'messenger' => [
                'transports' => [
                    'pol_target' => ['dsn' => 'doctrine://default?queue_name=pol_target&auto_setup=true', 'outbox' => 'doctrine://default?queue_name=pol_outbox&auto_setup=true', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
                    'pol_direct' => 'doctrine://default?queue_name=pol_direct&auto_setup=true',
                ],
                'routing' => [PolicyMessage::class => $routing],
            ],
            'insight' => ['transports' => ['overrides' => $overrides]],
        ]);
    }

    /**
     * @return list<string>
     */
    private function rows(string $queue): array
    {
        $rows = [];
        foreach ($this->businessConnection()->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ? ORDER BY id', [$queue]) as $row) {
            $rows[] = stripslashes((string) self::s($row, 'body'))."\n".(string) self::s($row, 'headers');
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function ms(array $row, string $key): int
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', (string) self::s($row, $key), new \DateTimeZone('UTC'));
        self::assertNotFalse($date, $key);

        return (int) $date->format('Uv');
    }
}
