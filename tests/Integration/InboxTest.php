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
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Inbox\InboxDiagnostics;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\NoHandlerMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\FailingMiddleware;

/**
 * Native inbox integration: only a positive native decision (record() === false) of exactly this delivery becomes a
 * skip record, recorded
 * at the successful worker end; other aborts never; the native deduplication and transaction stay unchanged.
 * Real redelivery duplicates: the stored transport row is delivered a second time.
 *
 * Proves [test-plan/TM-22, TM-31]
 */
final class InboxTest extends InsightTestCase
{
    public function testAPositivelyDetectedDuplicateIsJournalizedAsSkippedWithoutAttempt(): void
    {
        $this->inboxApp();
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('d1', writeBusinessRow: true), [new TraceStamp($trace, 1_796_000_000_000)]));
        $stored = $this->storedRow();
        $this->consume(['pol_inbox']);
        $this->deliverAgain($stored);
        $this->consume(['pol_inbox']);

        $rows = $this->executions();
        self::assertSame(['handled', 'skipped'], self::col($rows, 'outcome'));
        [$handled, $skip] = $rows;
        self::assertSame([null, 'inbox_duplicate'], [self::s($skip, 'attempt'), self::s($skip, 'skip_reason')], 'attempt null, no attempt increment');
        self::assertNotSame(self::s($handled, 'execution_id'), self::s($skip, 'execution_id'));
        self::assertSame($trace, self::s($skip, 'trace_id'), 'the existing Insight trace is taken over');
        self::assertSame(self::s($handled, 'message_id'), self::s($skip, 'message_id'));
        self::assertNotNull(self::s($skip, 'message_id'));
        self::assertSame([null, null, null, null, null, null], [self::s($skip, 'started_at'), self::s($skip, 'run_ms'), self::s($skip, 'memory_peak'), self::s($skip, 'queued_at'), self::s($skip, 'wait_ms'), self::s($skip, 'queue_latency_ms')], 'no artificial start, run time, memory or queue time');
        self::assertNotNull(self::s($skip, 'received_at'));
        self::assertNotNull(self::s($skip, 'finished_at'));
        self::assertTrue(null === $skip['handlers'] || [] === $skip['handlers'], 'no invented handler execution');
        self::assertNull(self::s($skip, 'error_class'));
        self::assertSame(1, $this->businessRows('d1'), 'native deduplication: one business effect');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM messenger_inbox'));
        $diagnostics = $this->service('vivace_messenger_insight.inbox.diagnostics');
        \assert($diagnostics instanceof InboxDiagnostics);
        self::assertSame(['active', ['pol_inbox'], 1], [$diagnostics->status, $diagnostics->transports, $diagnostics->duplicatesObserved]);
    }

    public function testADuplicateWithoutTraceGetsItsOwnTrace(): void
    {
        $this->inboxApp(['tracking' => ['auto_trace' => false]]);
        $this->bus()->dispatch(new PolicyMessage('d2'));
        $stored = $this->storedRow();
        $this->consume(['pol_inbox']);
        $this->deliverAgain($stored);
        $this->consume(['pol_inbox']);
        $rows = $this->executions();
        self::assertSame(['handled', 'skipped'], self::col($rows, 'outcome'));
        self::assertNotSame(self::s($rows[0], 'trace_id'), self::s($rows[1], 'trace_id'), 'no historical trace lookup');
        self::assertTrue(Uuid::isValid((string) self::s($rows[1], 'trace_id')));
    }

    public function testRegularProcessingAndOtherAbortsAreNeverSkips(): void
    {
        $this->inboxApp([], [NoHandlerMessage::class => ['pol_inbox']]);
        $this->bus()->dispatch(new PolicyMessage('d3', failTimes: 1)); // handler failure: rollback, retry handled
        $this->bus()->dispatch(new NoHandlerMessage('d3-none'));
        $this->consume(['pol_inbox'], 3);
        $rows = $this->executions();
        self::assertNotContains('skipped', self::col($rows, 'outcome'), 'no skip from a handler failure, a missing handler or a retry');
        self::assertSame(['retrying', 'handled'], self::col($rows, 'outcome'), 'the failed first processing is processed again, not skipped');
        self::assertSame(['1', '2'], self::col($rows, 'attempt'));
    }

    public function testAMiddlewareAbortBeforeTheHandlersIsNoSkip(): void
    {
        $this->inboxApp();
        $middleware = $this->service(FailingMiddleware::class);
        \assert($middleware instanceof FailingMiddleware);
        $middleware->remaining = 1; // the application middleware aborts the first delivery before the inbox and the handlers
        $this->bus()->dispatch(new PolicyMessage('d4'));
        $this->consume(['pol_inbox']);
        self::assertSame([], $this->executions(), 'no execution and no skip without a positive inbox decision');
        $this->consume(['pol_inbox']); // the retry is processed regularly
        self::assertSame(['handled'], self::col($this->executions(), 'outcome'));
        self::assertSame(['1'], self::col($this->executions(), 'attempt'), 'no handler start before: still the first business attempt');
    }

    public function testAMessageSwallowedByAnApplicationMiddlewareIsNoSkip(): void
    {
        $this->inboxApp();
        $middleware = $this->service(FailingMiddleware::class);
        \assert($middleware instanceof FailingMiddleware);
        $middleware->swallow = 1; // returned before the inbox and the handlers: the worker acknowledges it as handled
        $this->bus()->dispatch(new PolicyMessage('d8'));
        $this->consume(['pol_inbox']);
        self::assertSame([], $this->executions(), 'a handled delivery without handler start and without inbox decision is no skip');
    }

    public function testExcludedDuplicatesProduceNoSkip(): void
    {
        $this->inboxApp(['tracking' => ['exclude' => [PolicyMessage::class]]]);
        $this->bus()->dispatch(new PolicyMessage('d5', writeBusinessRow: true));
        $stored = $this->storedRow();
        $this->consume(['pol_inbox']);
        $this->deliverAgain($stored);
        $this->consume(['pol_inbox']);
        self::assertSame([], $this->executions(), 'tracking exclusions apply to skips');
        self::assertSame(1, $this->businessRows('d5'));
    }

    /**
     * Tracking priority combinations with the inbox: a skip is no missing handler, so a conditional Untracked(onlyWithoutHandler)
     * does not suppress it; a full Untracked does; an explicit TrackedStamp beats a configured exclusion.
     */
    public function testTrackingPrioritiesApplyToSkips(): void
    {
        $this->inboxApp(['tracking' => ['exclude' => [PolicyMessage::class]]], [
            \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ConditionalInboxMessage::class => ['pol_inbox'],
            \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\FullyUntrackedInboxMessage::class => ['pol_inbox'],
        ]);
        $this->bus()->dispatch(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ConditionalInboxMessage('p1'));
        $conditional = $this->storedRow();
        $this->bus()->dispatch(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\FullyUntrackedInboxMessage('p2'));
        $untracked = $this->storedRow();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('p3'), [new \Vivace\MessengerInsightBundle\Stamp\TrackedStamp()]));
        $tracked = $this->storedRow();
        $this->consume(['pol_inbox'], 3);
        foreach ([$conditional, $untracked, $tracked] as $row) {
            $this->deliverAgain($row);
        }
        $this->consume(['pol_inbox'], 3);
        $rows = $this->executions();
        $byClass = [];
        foreach ($rows as $row) {
            $byClass[substr((string) self::s($row, 'message_class'), (int) strrpos((string) self::s($row, 'message_class'), '\\') + 1)][] = self::s($row, 'outcome');
        }
        ksort($byClass);
        self::assertSame([
            'ConditionalInboxMessage' => ['handled', 'skipped'],
            'PolicyMessage' => ['handled', 'skipped'],
        ], $byClass, 'conditional untracked and explicit Tracked keep the skip; a full Untracked has neither execution nor skip');
    }

    public function testAnObservationFailureLeavesTheNativeDecisionAndWritesNoSkip(): void
    {
        $this->inboxApp([], [], ['inbox_fault' => true]);
        $this->bus()->dispatch(new PolicyMessage('d6', writeBusinessRow: true));
        $stored = $this->storedRow();
        $this->consume(['pol_inbox']);
        $this->deliverAgain($stored);
        $this->consume(['pol_inbox']);
        self::assertSame(['handled'], self::col($this->executions(), 'outcome'), 'I5: no skip without a bound observation');
        self::assertSame(1, $this->businessRows('d6'), 'native deduplication unchanged');
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_inbox'"), 'duplicate acknowledged natively');
        $diagnostics = $this->service('vivace_messenger_insight.inbox.diagnostics');
        \assert($diagnostics instanceof InboxDiagnostics);
        self::assertSame(1, $diagnostics->observationFailures);
    }

    public function testAnInboxDuplicateOnANoneTransport(): void
    {
        $this->inboxApp(['transports' => ['overrides' => ['pol_inbox' => ['stamp_mode' => 'none']]]]);
        $trace = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('d7', writeBusinessRow: true), [new TraceStamp($trace, null)]));
        $stored = $this->storedRow();
        self::assertStringNotContainsString(InsightNames::stampNamespace(), stripslashes($stored['body']));
        $this->consume(['pol_inbox']);
        $this->deliverAgain($stored);
        $this->consume(['pol_inbox']);
        $rows = $this->executions();
        self::assertSame(['handled', 'skipped'], self::col($rows, 'outcome'), 'native deduplication and skip record unchanged under none');
        self::assertNotSame($trace, self::s($rows[1], 'trace_id'), 'own trace: nothing Insight-owned crossed the none boundary');
        self::assertSame(self::s($rows[0], 'message_id'), self::s($rows[1], 'message_id'), 'the native message id links both (not changed by the policy)');
        self::assertSame(1, $this->businessRows('d7'));
    }

    public function testWithoutAnInboxTheObservationIsNotConfigured(): void
    {
        $this->bootApp();
        $diagnostics = $this->service('vivace_messenger_insight.inbox.diagnostics');
        \assert($diagnostics instanceof InboxDiagnostics);
        self::assertSame('not_configured', $diagnostics->status);
    }

    /**
     * @param array<string, mixed>        $insight
     * @param array<string, list<string>> $routing
     * @param array<string, mixed>        $options
     */
    private function inboxApp(array $insight = [], array $routing = [], array $options = []): void
    {
        $this->bootApp($options + [
            'messenger' => [
                'identity_stamps' => true, // the native inbox requires it; the application enables it
                'transports' => ['pol_inbox' => ['dsn' => 'doctrine://default?queue_name=pol_inbox&auto_setup=true', 'inbox' => ['enabled' => true], 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]]],
                'routing' => [PolicyMessage::class => ['pol_inbox']] + $routing,
            ],
            'insight' => $insight,
        ]);
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        (new CommandTester($application->find('messenger:setup-transports')))->execute([]);
    }

    /**
     * @return array{body: string, headers: string}
     */
    private function storedRow(): array
    {
        $row = $this->businessConnection()->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'pol_inbox' ORDER BY id DESC");
        self::assertIsArray($row);

        return ['body' => (string) self::s($row, 'body'), 'headers' => (string) self::s($row, 'headers')];
    }

    /**
     * @param array{body: string, headers: string} $row
     */
    private function deliverAgain(array $row): void
    {
        $now = new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC'));
        $this->businessConnection()->insert('messenger_messages', ['body' => $row['body'], 'headers' => $row['headers'], 'queue_name' => 'pol_inbox', 'created_at' => $now, 'available_at' => $now, 'delivered_at' => null], ['created_at' => Types::DATETIME_IMMUTABLE, 'available_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function businessRows(string $id): int
    {
        return $this->countRows("SELECT COUNT(*) FROM business_row WHERE id = '".$id."'");
    }
}
