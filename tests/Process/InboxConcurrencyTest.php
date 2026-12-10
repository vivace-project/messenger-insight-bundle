<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;

/**
 * Inbox scenarios I1-I6 with real native process concurrency and the productive inbox integration. The executors observe the
 * native inbox decision, the receiving process takes it over through the K2 report and records the skip at the
 * observed successful worker end. Real redelivery duplicates: the stored transport row is delivered again.
 *
 * Proves [test-plan/TM-111]
 */
final class InboxConcurrencyTest extends InsightTestCase
{
    public function testI1ASkipAndARegularProcessingOverlapWithoutMixing(): void
    {
        $this->inboxApp();
        $traceA = Uuid::v7()->toRfc4122();
        $this->bus()->dispatch(new Envelope(new PolicyMessage('i1-a', writeBusinessRow: true), [new TraceStamp($traceA, null)]));
        $storedA = $this->storedRow();
        $this->consumeParallel(1); // first processing of A, inbox record committed
        $this->bus()->dispatch(new PolicyMessage('i1-b', sleepMs: 900, writeBusinessRow: true)); // B: long handler
        $this->deliverAgain($storedA); // duplicate of A
        $this->consumeParallel(2);

        $byOutcome = $this->byOutcome();
        self::assertCount(2, $byOutcome['handled'] ?? []);
        self::assertCount(1, $byOutcome['skipped'] ?? []);
        $skip = $byOutcome['skipped'][0];
        [$a, $b] = $byOutcome['handled'];
        self::assertSame([$traceA, self::s($a, 'message_id'), null, 'inbox_duplicate'], [self::s($skip, 'trace_id'), self::s($skip, 'message_id'), self::s($skip, 'attempt'), self::s($skip, 'skip_reason')], 'the skip carries A, not B');
        self::assertNotSame(self::s($b, 'trace_id'), self::s($skip, 'trace_id'));
        self::assertSame('1', self::s($b, 'attempt'));
        self::assertLessThan(self::ms($b, 'finished_at'), self::ms($skip, 'received_at'), 'both deliveries in flight at the same time');
        self::assertNotSame(self::s($skip, 'worker'), self::s($b, 'worker'), 'different executors');
        self::assertSame([1, 1], [$this->businessRows('i1-a'), $this->businessRows('i1-b')]);
    }

    public function testI2I3TwoDeliveriesOfTheSameIdHandleOnceAndTheSecondIsSkipped(): void
    {
        $this->inboxApp();
        $this->bus()->dispatch(new PolicyMessage('i3', sleepMs: 1500, writeBusinessRow: true));
        $this->deliverAgain($this->storedRow());
        $this->consumeParallel(2);
        $byOutcome = $this->byOutcome();
        self::assertSame([1, 1], [\count($byOutcome['handled'] ?? []), \count($byOutcome['skipped'] ?? [])]);
        self::assertSame(1, $this->businessRows('i3'), 'one business effect');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM messenger_inbox'));
        self::assertSame(1, $this->runs('i3'), 'the handler ran once');
        $handled = $byOutcome['handled'][0];
        $skip = $byOutcome['skipped'][0];
        self::assertLessThan(1000, abs(self::ms($skip, 'received_at') - self::ms($handled, 'received_at')), 'both deliveries received at the same time');
        // the first processing commits after its handler slept 1500 ms; after that commit both deliveries end in any order
        self::assertGreaterThanOrEqual(self::ms($handled, 'received_at') + 1500 - 50, self::ms($skip, 'finished_at'), 'the second delivery waited for the commit of the first (native inbox)');
    }

    public function testI4AFirstProcessingRollsBackAndTheSecondProceedsWithoutSkip(): void
    {
        $this->inboxApp();
        $this->bus()->dispatch(new PolicyMessage('i4', failTimes: 1, sleepMs: 1500, writeBusinessRow: true));
        $this->deliverAgain($this->storedRow());
        $this->consumeParallel(2);
        $outcomes = self::col($this->executions(), 'outcome');
        sort($outcomes);
        self::assertSame(['handled', 'retrying'], $outcomes, 'no skip: the first processing rolled back, the second ran regularly');
        self::assertSame(['1', '1'], self::col($this->executions(), 'attempt'), 'both deliveries carry the stored envelope');
        self::assertSame(1, $this->businessRows('i4'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM messenger_inbox'));
        self::assertSame(2, $this->runs('i4'));
    }

    public function testI5AnObservationFailureLeavesTheNativeDeduplicationAndWritesNoSkip(): void
    {
        $this->inboxApp([], ['inbox_fault' => true]);
        $this->bus()->dispatch(new PolicyMessage('i5', writeBusinessRow: true));
        $stored = $this->storedRow();
        $this->consumeParallel(1);
        $this->deliverAgain($stored);
        $this->consumeParallel(1);
        self::assertSame(['handled'], self::col($this->executions(), 'outcome'), 'no skip journal without a bound observation');
        self::assertSame(1, $this->businessRows('i5'), 'native skip unchanged');
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_inbox'"), 'duplicate acknowledged natively');
    }

    public function testI6ExcludedDuplicatesUnderConcurrencyProduceNothing(): void
    {
        $this->inboxApp(['tracking' => ['exclude' => [PolicyMessage::class]]]);
        $this->bus()->dispatch(new PolicyMessage('i6', writeBusinessRow: true));
        $stored = $this->storedRow();
        $this->consumeParallel(1);
        $this->deliverAgain($stored);
        $this->deliverAgain($stored);
        $this->consumeParallel(2);
        self::assertSame([], $this->executions(), 'excluded: no execution and no skip record');
        self::assertSame(1, $this->businessRows('i6'));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_inbox'"));
    }

    /**
     * Combined context isolation: skips and regular deliveries alternate on two reused executor processes; every skip
     * carries exactly the trace and message id of its own original, no regular delivery is taken for a skip.
     */
    public function testSkipsAndRegularDeliveriesOnReusedExecutorsStayIsolated(): void
    {
        $this->inboxApp();
        $originals = [];
        foreach (['x1', 'x2', 'x3'] as $id) {
            $trace = Uuid::v7()->toRfc4122();
            $this->bus()->dispatch(new Envelope(new PolicyMessage($id), [new TraceStamp($trace, null)]));
            $originals[$id] = ['trace' => $trace, 'row' => $this->storedRow()];
        }
        $this->consumeParallel(3);
        foreach (['x1', 'x2', 'x3'] as $i => $id) {
            $this->bus()->dispatch(new PolicyMessage('y'.($i + 1), sleepMs: 150));
            $this->deliverAgain($originals[$id]['row']);
        }
        $this->consumeParallel(6);

        $rows = $this->executions();
        $byOutcome = $this->byOutcome();
        self::assertCount(3, $byOutcome['skipped'] ?? []);
        self::assertCount(6, $byOutcome['handled'] ?? []);
        $originalsByMessage = [];
        foreach (\array_slice($byOutcome['handled'], 0, 3) as $row) {
            $originalsByMessage[(string) self::s($row, 'message_id')] = self::s($row, 'trace_id');
        }
        foreach ($byOutcome['skipped'] as $skip) {
            self::assertArrayHasKey((string) self::s($skip, 'message_id'), $originalsByMessage, 'a skip belongs to an original, never to a regular y delivery');
            self::assertSame($originalsByMessage[(string) self::s($skip, 'message_id')], self::s($skip, 'trace_id'));
        }
        self::assertSame([1, 1, 1], [$this->runs('y1'), $this->runs('y2'), $this->runs('y3')]);
        $executors = [];
        foreach (\array_slice($rows, 3) as $row) {
            if (1 === preg_match('/>(\d+)$/', (string) self::s($row, 'worker'), $match)) {
                $executors[$match[1]] = ($executors[$match[1]] ?? 0) + 1;
            }
        }
        self::assertGreaterThanOrEqual(2, \count($executors), 'at least two executor processes');
        self::assertGreaterThanOrEqual(2, max($executors), 'an executor was reused for several deliveries');
    }

    /**
     * @param array<string, mixed> $insight
     * @param array<string, mixed> $options
     */
    private function inboxApp(array $insight = [], array $options = []): void
    {
        $this->bootApp($options + [
            'messenger' => [
                'identity_stamps' => true,
                'transports' => ['pol_inbox' => ['dsn' => 'doctrine://default?queue_name=pol_inbox&auto_setup=true', 'inbox' => ['enabled' => true], 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]]],
                'routing' => [PolicyMessage::class => ['pol_inbox']],
            ],
            'insight' => $insight,
        ]);
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        (new CommandTester($application->find('messenger:setup-transports')))->execute([]);
    }

    private function consumeParallel(int $limit): void
    {
        $process = $this->console(['messenger:consume', 'pol_inbox', '--concurrency=2', '--limit='.$limit, '--time-limit=60', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function byOutcome(): array
    {
        $result = [];
        foreach ($this->executions() as $row) {
            $result[(string) self::s($row, 'outcome')][] = $row;
        }

        return $result;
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

    private function runs(string $id): int
    {
        $file = $this->stateDir().'/counter-'.hash('xxh3', 'runs:'.$id);

        return is_file($file) ? (int) file_get_contents($file) : 0;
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
