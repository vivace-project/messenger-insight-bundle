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
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\UntrackedAsyncMessage;
use Vivace\MessengerInsightBundle\Worker\DeliveryOutcome;
use Vivace\MessengerInsightBundle\Worker\WorkerRegistry;
use Vivace\MessengerInsightBundle\Worker\WorkerView;

/**
 * Combined real native process concurrency: a raw failure
 * after the handlers (commit-like), a positive inbox skip, untracked processing and the interop/none stamp modes in
 * one worker run with the shared K2 report pool; then the same mix with a report pool the executors cannot share
 * (missing reports): no invented outcome, unclassified counters, business processing unaffected. The worker counters
 * are observed through the registry while the worker runs.
 *
 * Proves [test-plan/TM-49]
 */
final class K2CombinationProcessTest extends InsightTestCase
{
    private const array WORKERS = ['heartbeat_interval' => 1, 'update_interval' => 1, 'stale_after' => 3, 'stalled_after' => 3600, 'idle_ttl' => 30, 'busy_ttl' => 86400];

    public function testCommitFailureInboxSkipUntrackedInteropAndNoneUnderConcurrency(): void
    {
        $this->app();
        $this->dispatchMix();
        $view = $this->runWorker(8); // async 1, raw failure 2 (incl. retry), untracked 1, interop 1, none 1, inbox 2
        self::assertSame(1, $view->counters['inbox_skipped'], 'positive inbox decision through K2');
        self::assertSame(1, $view->counters['untracked_handled']);
        self::assertSame(1, $view->counters['tracked_retrying'], 'raw failure after the handlers: the native retry');
        self::assertSame(5, $view->counters['tracked_handled'], 'async 2 (incl. the retry), interop 1, none 1, inbox 1');
        self::assertSame(0, $view->counters['unclassified_handled'] + $view->counters['unclassified_retrying'] + $view->counters['unclassified_failed'], 'every report arrived');
        $rows = $this->executions();
        $outcomes = array_count_values(array_map(strval(...), self::col($rows, 'outcome')));
        ksort($outcomes); // executors write concurrently: the row order is no outcome order
        self::assertSame(['handled' => 5, 'retrying' => 1, 'skipped' => 1], $outcomes, 'journal: tracked executions and the skip only');
        $byTransport = array_count_values(array_map(strval(...), self::col($rows, 'transport')));
        self::assertSame(1, $byTransport['pol_interop'] ?? 0);
        self::assertSame(1, $byTransport['pol_none'] ?? 0);
    }

    public function testMissingReportsInventNoOutcome(): void
    {
        // a process-local pool: the executors publish where the receiving process cannot read (report outage)
        $this->app(['extensions' => ['framework' => ['cache' => ['directory' => '%mi_test.state_dir%/pools', 'pools' => ['cache.mi_test.unshared' => ['adapter' => 'cache.adapter.array']]]]], 'insight' => ['tracking' => ['report_cache_pool' => 'cache.mi_test.unshared']]]);
        $this->dispatchMix();
        $view = $this->runWorker(8); // async 1, raw failure 2 (incl. retry), untracked 1, interop 1, none 1, inbox 2
        self::assertSame(0, $view->counters['inbox_skipped'], 'without report the inbox decision is not known');
        self::assertSame(1, $view->counters['untracked_handled'], 'untracked processing needs no report');
        self::assertSame(1, $view->counters['unclassified_retrying'], 'the raw failure carries no HandlerFailedException: no positive handler proof');
        self::assertSame(6, $view->counters['unclassified_handled'], 'missing reports without positive proof stay unclassified');
        self::assertSame(0, $view->counters['tracked_handled'] + $view->counters['tracked_retrying'] + $view->counters['tracked_failed']);
        self::assertSame(0, $view->counters['failed_before_handler'], 'a missing report is never "failed before handler"');
        $handled = array_filter($this->executions(), static fn (array $r): bool => 'handled' === $r['outcome']);
        self::assertSame([], $handled, 'no execution without positive handler proof');
        self::assertSame(2, $this->countRows("SELECT COUNT(*) FROM business_row WHERE id IN ('inbox-1', 'async-ok')"), 'business processing unaffected (fail-open)');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function app(array $options = []): void
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive([
            'extensions' => ['framework' => ['cache' => ['directory' => '%mi_test.state_dir%/pools']]],
            'insight' => ['workers' => self::WORKERS, 'transports' => ['overrides' => ['pol_interop' => ['stamp_mode' => 'interop'], 'pol_none' => ['stamp_mode' => 'none']]]],
            'messenger' => [
                'identity_stamps' => true,
                'transports' => [
                    'pol_inbox' => ['dsn' => 'doctrine://default?queue_name=pol_inbox&auto_setup=true', 'inbox' => ['enabled' => true]],
                    'pol_interop' => ['dsn' => 'doctrine://default?queue_name=pol_interop&auto_setup=true', 'serializer' => 'messenger.transport.interop_serializer'],
                    'pol_none' => 'doctrine://default?queue_name=pol_none&auto_setup=true',
                ],
                'routing' => [PolicyMessage::class => ['pol_interop', 'pol_none']],
            ],
        ], $options);
        $this->bootApp($merged);
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        (new CommandTester($application->find('messenger:setup-transports')))->execute([]);
    }

    private function dispatchMix(): void
    {
        $this->bus()->dispatch(new AsyncMessage('async-ok', writeBusinessRow: true));
        $this->bus()->dispatch(new AsyncMessage('async-raw', failTimes: 1, failure: 'after')); // commit-like raw failure
        $this->bus()->dispatch(new UntrackedAsyncMessage('untracked'));
        $this->bus()->dispatch(new PolicyMessage('policy')); // interop and none
        // inbox: one regular delivery and its redelivery duplicate
        $this->bus()->dispatch(new Envelope(new PolicyMessage('inbox-1', writeBusinessRow: true), [new TraceStamp(Uuid::v7()->toRfc4122(), null), new \Symfony\Component\Messenger\Stamp\TransportNamesStamp(['pol_inbox'])]));
        $row = $this->businessConnection()->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'pol_inbox' ORDER BY id DESC");
        self::assertIsArray($row);
        $later = new \DateTimeImmutable('+2 seconds', new \DateTimeZone('UTC'));
        $this->businessConnection()->insert('messenger_messages', ['body' => $row['body'], 'headers' => $row['headers'], 'queue_name' => 'pol_inbox', 'created_at' => $later, 'available_at' => $later, 'delivered_at' => null], ['created_at' => Types::DATETIME_IMMUTABLE, 'available_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function runWorker(int $expected): WorkerView
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__).'/TestApplication/bin/console', 'messenger:consume', 'async', 'pol_interop', 'pol_none', 'pol_inbox', '--concurrency=2', '--time-limit=30', '--sleep=0.05'], null, [
            'MI_TEST_KERNEL_OPTIONS' => json_encode(array_diff_key($this->options, ['no_schema' => true, 'keep_state' => true]), \JSON_THROW_ON_ERROR),
        ], null, 120);
        $process->start();
        $registry = $this->service('mi_test.worker_registry');
        \assert($registry instanceof WorkerRegistry);
        $deadline = microtime(true) + 25;
        $view = null;
        while (microtime(true) < $deadline) {
            $view = $registry->list()->workers[0] ?? null;
            if (null !== $view && $expected === ($view->counters['received'] ?? 0) && 0 === $view->activeCount) {
                break;
            }
            usleep(100_000);
        }
        $process->stop(1);
        self::assertNotNull($view, 'worker registered');
        self::assertSame($expected, $view->counters['received'] ?? null, 'all deliveries observed: '.json_encode($view->counters));
        self::assertSame($view->counters['received'], array_sum(array_intersect_key($view->counters, array_flip(DeliveryOutcome::categories()))) + $view->activeCount, 'invariant');

        return $view;
    }
}
