<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Journal\RecordResult;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;

/**
 * Journal time budgets against a real pdo_mysql client without a database server: a
 * local TCP socket that accepts the connection but never sends the MySQL greeting stands for
 * "journal does not answer within normal time"; a closed port stands for "journal not reachable". Observed wall
 * times are reported (stderr); the assertions use generous upper limits (orienting, no hard
 * guarantee). The server variant (lock wait, read timeout on a running statement) is ServerJournalTest.
 */
final class JournalTimeBudgetTest extends InsightTestCase
{
    public function testUnresponsiveJournalIsBoundedAndTheBreakerOpens(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($server, $errstr ?? '');
        $port = self::port($server);
        $this->bootApp(['journal_url' => "mysql://mi:unused@127.0.0.1:$port/mi_test_unreachable?serverVersion=8.4.0", 'no_schema' => true]);
        $this->createBusinessSchema();
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);

        $timings = [];
        $results = [];
        for ($i = 0; $i < 4; ++$i) {
            $t0 = hrtime(true);
            $results[] = $recorder->record(self::record());
            $timings[] = round((hrtime(true) - $t0) / 1e6, 1);
        }
        fwrite(\STDERR, \sprintf("\n[time budget] unresponsive journal: record() wall ms %s, results %s, breaker %s\n", json_encode($timings), json_encode(array_map(static fn (RecordResult $r): string => $r->name, $results)), $recorder->breaker()->state()));
        self::assertSame([RecordResult::Dropped, RecordResult::Dropped, RecordResult::Dropped, RecordResult::BreakerOpen], $results);
        self::assertSame(CircuitBreaker::OPEN, $recorder->breaker()->state(), 'three failures open the breaker');
        foreach (\array_slice($timings, 0, 3) as $ms) {
            self::assertGreaterThan(1_000, $ms, 'the client really waited for the server');
            self::assertLessThan(8_000, $ms, 'bounded by the journal read budget (5 s) instead of the driver default (86 400 s), no repetition of a failed connect');
        }
        self::assertLessThan(50, $timings[3], 'open breaker: no further connection attempt');

        // the business processing is not changed by the unresponsive journal (fail-open)
        $this->bus()->dispatch(new AsyncMessage('budget-1', writeBusinessRow: true));
        $t0 = hrtime(true);
        $tester = $this->consume(['async'], 1);
        $consumeMs = round((hrtime(true) - $t0) / 1e6, 1);
        fwrite(\STDERR, \sprintf("[time budget] worker consume with open breaker: %s ms\n", $consumeMs));
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM business_row WHERE id = 'budget-1'"));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'message acknowledged');
        fclose($server);
    }

    public function testUnreachableJournalFailsFast(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $port = self::port($probe);
        fclose($probe); // closed port: connection refused
        $this->bootApp(['journal_url' => "mysql://mi:unused@127.0.0.1:$port/mi_test_unreachable?serverVersion=8.4.0", 'no_schema' => true]);
        $this->createBusinessSchema();
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        $t0 = hrtime(true);
        $result = $recorder->record(self::record());
        $ms = round((hrtime(true) - $t0) / 1e6, 1);
        fwrite(\STDERR, \sprintf("\n[time budget] unreachable journal (connection refused): %s ms, %s\n", $ms, $result->name));
        self::assertSame(RecordResult::Dropped, $result);
        self::assertLessThan(2_500, $ms, 'refused connection: at most the connect budget');
    }

    /**
     * @param resource $socket
     */
    private static function port($socket): int
    {
        $name = stream_socket_get_name($socket, false);
        self::assertIsString($name);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function createBusinessSchema(): void
    {
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $connection = $em->getConnection();
        foreach (['messenger_execution', 'messenger_schedule_pause', 'messenger_audit', 'messenger_messages', 'business_row'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $connection->executeStatement(self::BUSINESS_ROW_DDL);
    }

    private static function record(): ExecutionRecord
    {
        return new ExecutionRecord(Uuid::v7(), Uuid::v7(), 1, 'App\\Message', ExecutionMode::Async, Outcome::Handled, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
