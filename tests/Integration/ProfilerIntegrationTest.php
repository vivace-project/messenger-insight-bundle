<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;
use Vivace\MessengerInsightBundle\VivaceMessengerInsightBundle;

/**
 * WebProfiler in an isolated test application variant with Doctrine profiling enabled by the
 * application. The business connection is profiled normally; the automatically derived journal connection collects
 * nothing, so no journal statement, SQL parameter, payload, handler result, error detail or label marker reaches the
 * Doctrine debug data of the profiler.
 */
final class ProfilerIntegrationTest extends InsightTestCase
{
    public function testJournalDataNeverReachesTheDoctrineProfilerData(): void
    {
        $this->bootApp(['profiler' => true, 'insight' => ['tracking' => ['sync' => true]]]);
        $holder = $this->service('doctrine.debug_data_holder');
        \assert($holder instanceof \Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder);
        $holder->reset(); // only the measured actions, not the schema setup of the test base
        $stamps = [new LabelStamp('SECRET-PROFILER-LABEL'), new CapturePayloadStamp(true), new CaptureHandlerResultsStamp(true)];
        $this->bus()->dispatch(new Envelope(new SyncMessage('SECRET-PROFILER-PAYLOAD'), $stamps));
        try {
            $this->bus()->dispatch(new Envelope(new SyncMessage('SECRET-PROFILER-ERROR', fail: true), $stamps));
        } catch (HandlerFailedException) {
        }
        $this->businessConnection()->fetchOne("SELECT 'business-profiled'");
        self::assertSame(2, $this->countIn('SELECT COUNT(*) FROM messenger_execution'), 'precondition: journal written');
        $collector = $this->service('data_collector.doctrine');
        \assert($collector instanceof DoctrineDataCollector);
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();
        $queries = $collector->getQueries();
        self::assertNotEmpty($queries['default'] ?? [], 'business connection profiled as configured by the application');
        self::assertSame([], $queries[VivaceMessengerInsightBundle::JOURNAL_CONNECTION] ?? [], 'journal connection not profiled');
        $dump = serialize($queries);
        self::assertStringContainsString('business-profiled', $dump);
        self::assertStringNotContainsString('messenger_execution', $dump, 'no journal statement');
        self::assertStringNotContainsString('SECRET-PROFILER', $dump, 'no label, payload, result or error marker');
    }

    /**
     * Documented boundary (behavior kept): an explicitly configured journal connection
     * is used exactly as configured. If the application enables profiling (or logging) on it - DoctrineBundle's default
     * for both is %kernel.debug% - the journal statements and their parameters appear in the profiler; the application
     * developer is responsible for deliberately enabled diagnostics.
     */
    public function testAnExplicitJournalConnectionIsProfiledOnlyAsTheApplicationConfiguresIt(): void
    {
        // explicit journal on the platform of the run (server: same isolated database; own connection)
        $server = getenv('MI_TEST_DATABASE_URL');
        $journal = \is_string($server) && '' !== $server ? $server : 'sqlite:///'.sys_get_temp_dir().'/mi-profiler-journal-'.bin2hex(random_bytes(4)).'.db';
        $this->bootApp(['profiler' => true, 'journal_url' => $journal, 'insight' => ['tracking' => ['sync' => true]], 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['profiling' => true]]]]]]);
        $holder = $this->service('doctrine.debug_data_holder');
        \assert($holder instanceof \Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder);
        $holder->reset();
        $this->bus()->dispatch(new Envelope(new SyncMessage('explicit-journal'), [new LabelStamp('EXPLICIT-PROFILED-LABEL')]));
        $collector = $this->service('data_collector.doctrine');
        \assert($collector instanceof DoctrineDataCollector);
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();
        $dump = serialize($collector->getQueries()['insight_journal'] ?? []);
        self::assertStringContainsString('messenger_execution', $dump, 'explicit journal profiled because the application configured it');
        self::assertStringContainsString('EXPLICIT-PROFILED-LABEL', $dump, 'boundary: parameters visible; documented, not a safe default');
    }

    private function countIn(string $sql): int
    {
        $value = $this->journalConnection()->fetchOne($sql);

        return is_numeric($value) ? (int) $value : -1;
    }
}
