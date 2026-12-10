<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\FanOutMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ProbeMessage;

/**
 * Real native worker processes (messenger:consume in a separate PHP process): sequential worker and native process
 * concurrency with the report channel K2.
 *
 * Proves [test-plan/TM-02, TM-03, TM-04, TM-06, TM-102]
 */
final class WorkerProcessTest extends InsightTestCase
{
    public function testSequentialWorkerProcessRetriesUnderOneTrace(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('p-retry', failTimes: 2));
        $this->bus()->dispatch(new AsyncMessage('p-raw', failTimes: 1, failure: 'after'));
        $process = $this->console(['messenger:consume', 'async', '--limit=5', '--time-limit=60', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $rows = $this->executions();
        self::assertCount(5, $rows);
        $byTrace = [];
        foreach ($rows as $row) {
            $byTrace[(string) self::s($row, 'trace_id')][] = [self::i($row, 'attempt'), self::s($row, 'outcome')];
        }
        sort($byTrace);
        self::assertContains([[1, 'retrying'], [2, 'retrying'], [3, 'handled']], $byTrace);
        self::assertContains([[1, 'retrying'], [2, 'handled']], $byTrace);
        foreach ($rows as $row) {
            self::assertStringNotContainsString('>', (string) self::s($row, 'worker'), 'sequential worker: no executor part');
        }
    }

    /**
     * Context isolation scenarios under native process concurrency: C2 the same stored
     * envelope delivered twice, C3 fan-out over two receivers, C4 the same PHP message object dispatched twice.
     */
    public function testContextIsolationOfDuplicatedEnvelopesFanOutAndReusedObjects(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('c2', sleepMs: 150));
        $business = $this->businessConnection();
        $business->executeStatement('INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at, delivered_at) SELECT body, headers, queue_name, created_at, available_at, delivered_at FROM messenger_messages');
        $reused = new AsyncMessage('c4', sleepMs: 150);
        $this->bus()->dispatch($reused);
        $this->bus()->dispatch($reused);
        $this->bus()->dispatch(new FanOutMessage('c3'));
        $process = $this->console(['messenger:consume', 'async', 'async_b', '--concurrency=2', '--limit=6', '--time-limit=90', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $rows = $this->executions();
        self::assertCount(6, $rows);
        self::assertCount(6, array_unique(array_map(strval(...), self::col($rows, 'execution_id'))), 'one execution per delivery');
        $byTrace = [];
        foreach ($rows as $row) {
            self::assertSame('handled', self::s($row, 'outcome'));
            self::assertSame(1, self::i($row, 'attempt'));
            self::assertMatchesRegularExpression('/^[^:]+:\d+>\d+$/', (string) self::s($row, 'worker'));
            $byTrace[(string) self::s($row, 'trace_id')][] = (string) self::s($row, 'transport');
        }
        $shapes = array_map(static function (array $transports): string {
            sort($transports);

            return implode(',', $transports);
        }, array_values($byTrace));
        sort($shapes);
        self::assertSame(['async', 'async', 'async,async', 'async,async_b'], $shapes, 'C2: one trace, two executions; C3: one trace over both receivers; C4: two traces');
    }

    /**
     * C7: context cleanup under native process concurrency. Two executor processes
     * are reused for successive deliveries with handler success, handler failure (retried) and nested synchronous
     * dispatches; a test-internal probe records the Insight context state inside the executor at every handler call.
     * Orienting short run, no long-term stability evidence.
     */
    public function testContextCleanupUnderProcessConcurrency(): void
    {
        $this->bootApp();
        for ($i = 1; $i <= 10; ++$i) {
            $this->bus()->dispatch(new ProbeMessage('p'.$i, failTimes: \in_array($i, [3, 7], true) ? 1 : 0, nested: \in_array($i, [2, 6], true)));
        }
        $process = $this->console(['messenger:consume', 'async', '--concurrency=2', '--limit=12', '--time-limit=90', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $lines = file($this->stateDir().'/c7-probe.jsonl', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [];
        $probes = [];
        foreach ($lines as $line) {
            $probe = json_decode($line, true, 8, \JSON_THROW_ON_ERROR);
            self::assertIsArray($probe);
            self::assertIsString($probe['id'] ?? null);
            self::assertIsInt($probe['attempt'] ?? null);
            self::assertIsInt($probe['pid'] ?? null);
            self::assertIsInt($probe['handled_before'] ?? null);
            self::assertIsArray($probe['before'] ?? null);
            self::assertIsString($probe['before']['delivery'] ?? null);
            self::assertIsString($probe['before']['execution'] ?? null);
            $nested = $probe['after_nested'] ?? null;
            self::assertTrue(null === $nested || \is_array($nested));
            $probes[] = ['id' => $probe['id'], 'attempt' => $probe['attempt'], 'pid' => $probe['pid'], 'handled_before' => $probe['handled_before'], 'before' => $probe['before'], 'delivery' => $probe['before']['delivery'], 'execution' => $probe['before']['execution'], 'after_nested' => $nested];
        }
        self::assertCount(12, $probes, '10 deliveries plus 2 retries');
        $byPid = [];
        foreach ($probes as $probe) {
            $byPid[$probe['pid']][] = $probe;
            $before = $probe['before'];
            self::assertSame(1, $before['depth'], 'only the frame of this delivery');
            self::assertSame(1, $before['frames']);
            self::assertTrue($before['claimed'], 'the executor claimed its own delivery');
            self::assertSame(0, $before['leftover_resets'], 'the native service reset never found a leftover frame');
            self::assertSame(0, $before['deferred']);
            self::assertSame($probe['handled_before'], $before['resets'], 'one native service reset after every earlier delivery of this executor');
            if (null !== $probe['after_nested']) {
                self::assertSame(1, $probe['after_nested']['frames'], 'nested synchronous frame cleaned up');
                self::assertSame($before['delivery'], $probe['after_nested']['delivery']);
            }
        }
        self::assertGreaterThanOrEqual(2, \count($byPid), 'several executor processes');
        self::assertGreaterThanOrEqual(3, max(array_map(\count(...), $byPid)), 'executor processes are reused');
        $deliveries = array_column($probes, 'delivery');
        self::assertCount(12, array_unique($deliveries), 'no delivery context survives into another delivery');
        $afterFailure = 0;
        foreach ($byPid as $list) {
            for ($i = 1, $n = \count($list); $i < $n; ++$i) {
                $afterFailure += \in_array($list[$i - 1]['id'], ['p3', 'p7'], true) && 1 === $list[$i - 1]['attempt'] ? 1 : 0;
            }
        }
        self::assertGreaterThanOrEqual(1, $afterFailure, 'a delivery after a handler failure in the same executor');

        $rows = $this->executions();
        $async = array_values(array_filter($rows, static fn (array $r): bool => 'async' === $r['execution_mode']));
        self::assertCount(12, $async);
        self::assertCount(2, array_filter($rows, static fn (array $r): bool => 'sync' === $r['execution_mode']), 'nested children journaled');
        $executionIds = array_column($probes, 'execution');
        sort($executionIds);
        $journalIds = array_map(strval(...), self::col($async, 'execution_id'));
        sort($journalIds);
        self::assertSame($executionIds, $journalIds, 'every executor context reached the journal through its delivery id (K2)');
        foreach ($async as $row) {
            self::assertSame(1, preg_match('/>(\d+)$/', (string) self::s($row, 'worker'), $m));
            self::assertArrayHasKey((int) $m[1], $byPid, 'executor pid of the journal row is a probed executor');
        }
        $outcomes = array_count_values(array_map(strval(...), self::col($async, 'outcome')));
        ksort($outcomes); // executors write concurrently: the row order is no outcome order
        self::assertSame(['handled' => 10, 'retrying' => 2], $outcomes);

        // the worker processes boot with the options as console() passes them (other cache directory than this process)
        $_SERVER['MI_TEST_KERNEL_OPTIONS'] = json_encode(array_diff_key($this->options, ['no_schema' => true, 'keep_state' => true]), \JSON_THROW_ON_ERROR);
        try {
            $consoleKernel = new \Vivace\MessengerInsightBundle\Tests\TestApplication\Kernel('test', false, \Vivace\MessengerInsightBundle\Tests\TestApplication\Kernel::optionsFromEnvironment());
        } finally {
            unset($_SERVER['MI_TEST_KERNEL_OPTIONS']);
        }
        $pools = $consoleKernel->getCacheDir().'/pools';
        self::assertDirectoryExists($pools, 'report pool of the worker processes');
        $leftover = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pools, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            $leftover += str_contains((string) file_get_contents($file->getPathname()), 'mi_report_') ? 1 : 0;
        }
        self::assertSame(0, $leftover, 'no report left in the report cache');
    }

    public function testProcessConcurrencyReportsSuccessAndFailureThroughK2(): void
    {
        $this->bootApp();
        for ($i = 1; $i <= 4; ++$i) {
            $this->bus()->dispatch(new AsyncMessage('c-'.$i, sleepMs: 100));
        }
        $this->bus()->dispatch(new AsyncMessage('c-fail', failTimes: 1));
        $this->bus()->dispatch(new AsyncMessage('c-raw', failTimes: 1, failure: 'after'));
        $this->bus()->dispatch(new AsyncMessage('c-child', dispatchChild: true));
        $process = $this->console(['messenger:consume', 'async', '--concurrency=2', '--limit=9', '--time-limit=90', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $rows = $this->executions();
        $async = array_values(array_filter($rows, static fn (array $r): bool => 'async' === $r['execution_mode']));
        $sync = array_values(array_filter($rows, static fn (array $r): bool => 'sync' === $r['execution_mode']));
        self::assertCount(9, $async, 'every processing journaled once through the report channel');
        self::assertCount(1, $sync, 'nested synchronous child recorded in the executor');
        foreach ($async as $row) {
            self::assertMatchesRegularExpression('/^[^:]+:\d+>\d+$/', (string) self::s($row, 'worker'), 'executor measured and reported: hostname:parentPid>executorPid');
            self::assertNotNull($row['run_ms'], 'run time measured in the executor');
            self::assertNotNull($row['started_at']);
            self::assertTrue(Uuid::isValid((string) self::s($row, 'worker_id')));
        }
        $outcomes = array_count_values(array_map(strval(...), self::col($async, 'outcome')));
        ksort($outcomes); // executors write concurrently: the row order is no outcome order
        self::assertSame(['handled' => 7, 'retrying' => 2], $outcomes);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'queue drained');
        $failed = array_values(array_filter($async, static fn (array $r): bool => 'retrying' === $r['outcome']));
        foreach ($failed as $row) {
            self::assertNotNull($row['error_class'], 'receiving process redacts the native exception');
        }
    }

    public function testReportCacheOutageKeepsTheBusinessOutcome(): void
    {
        // a process-local array pool is not shared: executors publish where the receiving process cannot read (outage)
        $this->bootApp(['extensions' => ['framework' => ['cache' => ['pools' => ['cache.mi_test.unshared' => ['adapter' => 'cache.adapter.array']]]]], 'insight' => ['tracking' => ['report_cache_pool' => 'cache.mi_test.unshared']]]);
        $this->bus()->dispatch(new AsyncMessage('o-ok-1'));
        $this->bus()->dispatch(new AsyncMessage('o-ok-2'));
        $this->bus()->dispatch(new AsyncMessage('o-fail', failTimes: 1));
        $process = $this->console(['messenger:consume', 'async', '--concurrency=2', '--limit=4', '--time-limit=60', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'business processing unaffected by the cache outage');
        $rows = $this->executions();
        self::assertSame(['retrying'], self::col($rows, 'outcome'), 'only the positive handler proof (HandlerFailedException) gives a reduced execution; successes without report are not invented');
        $reduced = $rows[0];
        self::assertNull($reduced['run_ms'], 'reduced execution: unknown measurements stay null');
        self::assertNull($reduced['started_at']);
        self::assertSameJson([['name' => 'Vivace\\MessengerInsightBundle\\Tests\\TestApplication\\Handler\\TestHandlers::async', 'status' => 'failed', 'run_ms' => null, 'error_class' => \DomainException::class]], $reduced['handlers']);
        self::assertStringNotContainsString('>', (string) self::s($reduced, 'worker'), 'no false executor attribution');
    }

    /**
     * Report cache outage combined with a throwing logger and a raw (commit-like) failure without report:
     * business processing and native retry unchanged; only the HandlerFailedException gives a reduced execution, the
     * raw failure and the successes create none.
     */
    public function testReportCacheOutageWithFailingLoggerAndRawFailure(): void
    {
        $this->bootApp(['extensions' => ['framework' => ['cache' => ['pools' => ['cache.mi_test.unshared' => ['adapter' => 'cache.adapter.array']]]]], 'insight' => ['tracking' => ['report_cache_pool' => 'cache.mi_test.unshared']]]);
        touch($this->stateDir().'/logger-throws');
        $this->bus()->dispatch(new AsyncMessage('co-ok', writeBusinessRow: true));
        $this->bus()->dispatch(new AsyncMessage('co-handler', failTimes: 1));
        $this->bus()->dispatch(new AsyncMessage('co-raw', failTimes: 1, failure: 'after'));
        $process = $this->console(['messenger:consume', 'async', '--concurrency=2', '--limit=5', '--time-limit=60', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'all retries processed, queue drained');
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM business_row WHERE id = 'co-ok'"));
        $rows = $this->executions();
        self::assertSame(['retrying'], self::col($rows, 'outcome'), 'only the positive handler proof gives a (reduced) execution');
        self::assertNull($rows[0]['run_ms']);
    }

    public function testJournalOutageUnderProcessConcurrencyIsFailOpen(): void
    {
        $this->bootApp();
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        for ($i = 1; $i <= 4; ++$i) {
            $this->bus()->dispatch(new AsyncMessage('jo-'.$i, dispatchChild: 1 === $i));
        }
        $process = $this->console(['messenger:consume', 'async', '--concurrency=2', '--limit=4', '--time-limit=60', '--sleep=0.05']);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'business processing of receiving and executor processes unaffected');
        $log = (string) @file_get_contents($this->stateDir().'/log.jsonl');
        self::assertStringContainsString('journal record not persisted', $log, 'fallback log written');
        self::assertStringNotContainsString('SECRET', $log);
    }
}
