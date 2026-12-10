<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Server;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ConnectionRegistry;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\PhysicalSchemaInspector;
use Vivace\MessengerInsightBundle\Journal\ConnectionErrors;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Journal\RecordResult;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;

/**
 * Server database evidence (MySQL 8.4 / MariaDB >= 10.11) for a throwaway test database:
 * physical schema incl. collation and DATETIME(3), comparison semantics,
 * UTC round trip with another session time zone, BIGINT durations, journal independence in separate sessions
 *, time budgets and a real server-side connection loss.
 * Testsuite "server" (not part of the default run); requires MI_TEST_DATABASE_URL to a MySQL/MariaDB database.
 */
final class ServerJournalTest extends InsightTestCase
{
    protected function setUp(): void
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        if (!\is_string($url) || !str_starts_with($url, 'mysql')) {
            self::fail('Testsuite "server" requires MI_TEST_DATABASE_URL=mysql://... or mysqli://... (see CONTRIBUTING.md).');
        }
    }

    public function testPhysicalSchemaAndNegativeControl(): void
    {
        $this->bootApp();
        $connection = $this->journalConnection();
        self::assertInstanceOf(AbstractMySQLPlatform::class, $connection->getDatabasePlatform());
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $expected = PhysicalSchemaInspector::expectedNullability($em);
        self::assertSame([], (new PhysicalSchemaInspector())->verify($connection, $expected), 'collation, DATETIME(3), BIGINT, nullability');
        $connection->executeStatement('ALTER TABLE messenger_execution MODIFY finished_at DATETIME NOT NULL');
        $connection->executeStatement('ALTER TABLE messenger_execution MODIFY message_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL');
        $deviations = (new PhysicalSchemaInspector())->verify($connection, $expected);
        self::assertContains('messenger_execution.finished_at: DATETIME(3) expected, found datetime(0)', $deviations);
        self::assertContains('messenger_execution.message_id: collation utf8mb4_bin expected, found utf8mb4_general_ci', $deviations);
    }

    public function testComparisonSemanticsUtcAndBigint(): void
    {
        $this->bootApp();
        $connection = $this->journalConnection();
        $connection->executeStatement("SET time_zone = '+05:00'");
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        $finished = new \DateTimeImmutable('2026-12-01 10:00:00.123', new \DateTimeZone('UTC'));
        self::assertSame(RecordResult::Inserted, $recorder->record($this->record(messageId: 'Msg-ABC', label: 'Rechnung Ä', tags: ['a_b'], finishedAt: $finished, runMs: 3_000_000_000)));
        self::assertSame('2026-12-01 10:00:00.123', $connection->fetchOne('SELECT finished_at FROM messenger_execution'), 'UTC stored independently of the session time zone');
        self::assertSame(0, $this->countIn($connection, "SELECT COUNT(*) FROM messenger_execution WHERE message_id = 'msg-abc'"), 'technical identities compare exactly (utf8mb4_bin)');
        self::assertSame(1, $this->countIn($connection, "SELECT COUNT(*) FROM messenger_execution WHERE label = 'rechnung ä'"), 'human text case-insensitive (utf8mb4_unicode_ci)');
        self::assertSame(0, $this->countIn($connection, "SELECT COUNT(*) FROM messenger_execution WHERE tag_path LIKE '%|a!_c|%' ESCAPE '!'"), 'LIKE escaping of hierarchical tags');
        self::assertSame(1, $this->countIn($connection, "SELECT COUNT(*) FROM messenger_execution WHERE tag_path LIKE '%|a!_b|%' ESCAPE '!'"));
        $runMs = $connection->fetchOne('SELECT run_ms FROM messenger_execution');
        self::assertIsNumeric($runMs);
        self::assertSame('3000000000', (string) $runMs, 'run_ms BIGINT without capping');
    }

    public function testJournalIndependentOfAnOpenBusinessTransaction(): void
    {
        $this->bootApp();
        $business = $this->businessConnection();
        $business->beginTransaction();
        $this->bus()->dispatch(new SyncMessage('server-tx'));
        $business->rollBack();
        self::assertSame(1, $this->countIn($this->journalConnection(), 'SELECT COUNT(*) FROM messenger_execution'), 'separate session: journal persisted after business rollback');
    }

    /**
     * Actual server-session independence (CONNECTION_ID), also when the business connection is persistent
     * (the derived journal is not) and for an explicit dedicated journal next to two business connections. The last
     * part shows the reason for rejecting persistent journal connections: two persistent connections with identical
     * parameters share one server session in the same process.
     */
    public function testJournalRunsInItsOwnServerSession(): void
    {
        $this->bootApp(['extensions' => ['doctrine' => ['dbal' => ['persistent' => true]]], 'no_schema' => true]);
        $business = $this->businessConnection();
        $sessions = [self::sessionOf($business), self::sessionOf($this->journalConnection())];
        self::assertNotSame($sessions[0], $sessions[1], 'derived journal of a persistent business connection: own session');
        $url = getenv('MI_TEST_DATABASE_URL');
        \assert(\is_string($url));
        $params = (new DsnParser(['mysql' => 'pdo_mysql', 'mysqli' => 'mysqli']))->parse($url);
        $first = DriverManager::getConnection(['persistent' => true] + $params);
        $second = DriverManager::getConnection(['persistent' => true] + $params);
        $shared = [self::sessionOf($first), self::sessionOf($second)];
        fwrite(\STDERR, \sprintf("\n[measurement] sessions business/derived journal %s/%s; two persistent connections with identical parameters %s/%s\n", $sessions[0], $sessions[1], $shared[0], $shared[1]));
        if ('mysqli' === ($params['driver'] ?? null)) {
            // mysqli pools persistent links ("p:" host prefix) per process; whether two simultaneously open links share a
            // session is recorded above as an observation, not asserted (the rejection does not depend on it)
            self::assertNotSame('', $shared[0].$shared[1], 'mysqli: both persistent links answered');
        } else {
            self::assertSame($shared[0], $shared[1], 'reason for the rejection: persistent connections with identical parameters share the session');
        }
        $first->close();
        $second->close();
        $business->close();

        $this->bootApp(['second_connection' => true, 'insight' => ['journal' => ['connection' => 'journal_dedicated']], 'no_schema' => true]);
        $doctrine = $this->service('doctrine');
        \assert($doctrine instanceof ConnectionRegistry);
        $ids = [];
        foreach (['default', 'second'] as $name) {
            $connection = $doctrine->getConnection($name);
            \assert($connection instanceof Connection);
            $ids[] = self::sessionOf($connection);
        }
        $ids[] = self::sessionOf($this->journalConnection());
        self::assertCount(3, array_unique($ids), 'explicit journal, default and second business connection: three sessions');
    }

    private static function sessionOf(Connection $connection): string
    {
        $id = $connection->fetchOne('SELECT CONNECTION_ID()');

        return \is_scalar($id) ? (string) $id : '';
    }

    public function testLockWaitBudgetAndRealConnectionLoss(): void
    {
        $this->bootApp();
        $journal = $this->journalConnection();
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        $record = $this->record();
        // another session holds the row lock of the same execution id (uncommitted insert)
        $other = $this->secondConnection();
        $other->beginTransaction();
        [$row, $types] = ExecutionRecorder::row($record);
        $other->insert('messenger_execution', $row, $types);
        $started = hrtime(true);
        $result = $recorder->record($record);
        $elapsed = (hrtime(true) - $started) / 1e9;
        $other->rollBack();
        self::assertSame(RecordResult::Dropped, $result, 'lock wait timeout, one repetition, then dropped');
        self::assertGreaterThanOrEqual(3.5, $elapsed);
        self::assertLessThan(8.0, $elapsed, \sprintf('bounded by 2 x innodb_lock_wait_timeout=2 s (observed %.2f s)', $elapsed));

        fwrite(\STDERR, \sprintf("\n[measurement] lock wait: %s after %.2f s (2 x innodb_lock_wait_timeout=2 s, one repetition)\n", $result->name, $elapsed));

        // real server-side connection loss: how do driver and DBAL classify a statement on a killed session?
        $probe = $this->secondConnection();
        $probe->fetchOne('SELECT 1');
        $probeId = $probe->fetchOne('SELECT CONNECTION_ID()');
        $this->secondConnection()->executeStatement('KILL '.(is_numeric($probeId) ? (int) $probeId : 0));
        $lost = false;
        try {
            $probe->fetchOne('SELECT 1');
            $killed = 'answered';
        } catch (\Throwable $e) {
            $killed = $e::class.' (code '.$e->getCode().')';
            $lost = ConnectionErrors::lostDuringStatement($e);
        }

        // the session of the journal is killed before the insert; the repetition follows the classification of a lost
        // connection (ConnectionLost or the client errors 2013/2055): repeated once with the same execution id after a
        // reconnect, other errors are dropped
        $journal->fetchOne('SELECT 1');
        $id = $journal->fetchOne('SELECT CONNECTION_ID()');
        $this->secondConnection()->executeStatement('KILL '.(is_numeric($id) ? (int) $id : 0));
        $before = $this->countIn($this->secondConnection(), 'SELECT COUNT(*) FROM messenger_execution');
        $started = hrtime(true);
        $result = $recorder->record($this->record());
        $elapsed = (hrtime(true) - $started) / 1e6;
        $after = $this->countIn($this->secondConnection(), 'SELECT COUNT(*) FROM messenger_execution');
        fwrite(\STDERR, \sprintf("[measurement] statement on a killed session: %s; recorder after KILL of the journal session: %s in %.1f ms, rows +%d\n", $killed, $result->name, $elapsed, $after - $before));
        self::assertNotSame('answered', $killed);
        if ($lost) {
            self::assertTrue($result->persisted(), 'connection loss repeated once with the same execution id after reconnect (observed '.$result->name.')');
            self::assertSame($before + 1, $after);
        } else {
            self::assertSame(RecordResult::Dropped, $result, 'not classified as a lost connection: dropped without repetition');
            self::assertSame($before, $after);
        }
        self::assertSame('1', self::text($this->businessConnection()->fetchOne('SELECT 1')), 'business connection unaffected');
    }

    /**
     * The technical attempt maximum (journal column attempt INT) is stored and read back exactly; a not
     * representable attempt is stored as null (no saturation, no schema change).
     */
    public function testAttemptTechnicalMaximumAndNullOnTheIntColumn(): void
    {
        $this->bootApp();
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        foreach ([2_147_483_647, 1_000_000_000, null] as $attempt) {
            $record = new ExecutionRecord(Uuid::v7(), Uuid::v7(), $attempt, 'App\\Message', ExecutionMode::Async, Outcome::Handled, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            self::assertSame(RecordResult::Inserted, $recorder->record($record));
            $stored = $this->secondConnection()->fetchOne("SELECT attempt FROM messenger_execution WHERE execution_id = UNHEX('".str_replace('-', '', $record->executionId->toRfc4122())."')");
            self::assertSame(null === $attempt ? null : (string) $attempt, null === $stored ? null : self::text($stored));
        }
    }

    public function testEffectiveJournalDriverOptionsAreLimitedToTheJournalConnection(): void
    {
        $iniBefore = \ini_get('mysqlnd.net_read_timeout');
        $this->bootApp();
        $journal = $this->journalConnection();
        $journal->fetchOne('SELECT 1');
        $iniAfter = \ini_get('mysqlnd.net_read_timeout');
        $business = $this->businessConnection();
        $journalLockWait = self::text($journal->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
        $businessLockWait = self::text($business->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
        $globalLockWait = self::text($business->fetchOne('SELECT @@GLOBAL.innodb_lock_wait_timeout'));
        $driver = self::text($journal->getParams()['driver'] ?? 'unknown');
        fwrite(\STDERR, \sprintf("\n[measurement] journal driver %s; mysqlnd.net_read_timeout before/after the journal connect %s/%s; innodb_lock_wait_timeout journal %s, business %s, global %s\n", $driver, var_export($iniBefore, true), var_export($iniAfter, true), $journalLockWait, $businessLockWait, $globalLockWait));
        $url = (string) getenv('MI_TEST_DATABASE_URL');
        self::assertSame(str_starts_with($url, 'mysqli') ? 'mysqli' : 'pdo_mysql', $driver, 'driver of the run (MI_DB_DRIVER)');
        self::assertSame($iniBefore, $iniAfter, 'the process-wide driver setting is restored after the journal connect');
        self::assertSame('2', $journalLockWait, 'InnoDB lock wait 2 s on the journal session');
        self::assertSame($globalLockWait, $businessLockWait, 'business session keeps the server setting');
    }

    /**
     * The read budget applies to statements after a completed connect (not only to the handshake), and only to
     * the journal connection: a business statement longer than the budget still answers.
     */
    public function testReadTimeoutAppliesToStatementsAfterACompletedConnect(): void
    {
        $this->bootApp();
        $journal = $this->journalConnection();
        self::assertSame('1', self::text($journal->fetchOne('SELECT 1')), 'journal connect completed');
        $business = $this->businessConnection();
        $started = hrtime(true);
        $answer = self::text($business->fetchOne('SELECT SLEEP(6)'));
        $businessElapsed = (hrtime(true) - $started) / 1e9;
        $started = hrtime(true);
        try {
            $journal->fetchOne('SELECT SLEEP(12)');
            $outcome = 'answered';
        } catch (\Throwable $e) {
            $outcome = $e::class.' (code '.$e->getCode().')';
        }
        $elapsed = (hrtime(true) - $started) / 1e9;
        fwrite(\STDERR, \sprintf("\n[measurement] business SELECT SLEEP(6): %s after %.2f s; journal SELECT SLEEP(12) after completed connect: %s after %.2f s\n", $answer, $businessElapsed, $outcome, $elapsed));
        self::assertSame('0', $answer, 'business connection without journal budget answers after 6 s');
        self::assertGreaterThan(5.5, $businessElapsed);
        self::assertStringStartsWith(ConnectionLost::class, $outcome, 'read timeout of the journal connection (mysqlnd: server has gone away)');
        self::assertGreaterThan(4.5, $elapsed);
        self::assertLessThan(9.0, $elapsed);
    }

    /**
     * R04 and R02 on a real server: a journal insert that waits for a table lock is bounded by the read budget, repeated
     * once after a reconnect, the breaker opens after three failed records, skips without any attempt and recovers
     * after the cooldown; the unique execution id never produces duplicates, even when abandoned server-side
     * statements complete later.
     */
    public function testRecorderUnderARealReadTimeoutRepeatsOnceOpensAndRecovers(): void
    {
        $this->bootApp(['insight' => ['journal' => ['circuit_breaker' => ['cooldown' => 1]]]]);
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        $this->journalConnection()->fetchOne('SELECT 1');
        $locker = $this->secondConnection();
        $locker->executeStatement('LOCK TABLES messenger_execution WRITE');
        $ids = [];
        $results = [];
        $timings = [];
        try {
            for ($i = 0; $i < 4; ++$i) {
                $record = $this->record();
                $ids[] = $record->executionId;
                $started = hrtime(true);
                $results[] = $recorder->record($record)->name;
                $timings[] = round((hrtime(true) - $started) / 1e6, 1);
            }
            $business = self::text($this->businessConnection()->fetchOne('SELECT 1'));
        } finally {
            $locker->executeStatement('UNLOCK TABLES');
        }
        $state = $recorder->breaker()->state();
        usleep(1_200_000);
        $started = hrtime(true);
        $probe = $recorder->record($this->record())->name;
        $probeMs = round((hrtime(true) - $started) / 1e6, 1);
        usleep(500_000);
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = $this->countIn($this->secondConnection(), "SELECT COUNT(*) FROM messenger_execution WHERE execution_id = UNHEX('".str_replace('-', '', $id->toRfc4122())."')");
        }
        fwrite(\STDERR, \sprintf("\n[measurement] insert waiting for a table lock: results %s, wall ms %s, breaker %s, journal errors %d, probe after cooldown %s in %.1f ms, rows per execution id after unlock %s\n", json_encode($results), json_encode($timings), $state, $recorder->journalErrors, $probe, $probeMs, json_encode($rows)));
        self::assertSame(['Dropped', 'Dropped', 'Dropped', 'BreakerOpen'], $results);
        foreach (\array_slice($timings, 0, 3) as $ms) {
            self::assertGreaterThan(9_000, $ms, 'two inserts, each bounded by the 5 s read budget');
            self::assertLessThan(16_000, $ms);
        }
        self::assertLessThan(50, $timings[3], 'open breaker: no attempt');
        self::assertSame('1', $business, 'business connection unaffected');
        self::assertSame('open', $state);
        self::assertSame('Inserted', $probe, 'half-open probe after the cooldown closes the breaker');
        self::assertSame('closed', $recorder->breaker()->state());
        foreach ($rows as $count) {
            self::assertLessThanOrEqual(1, $count, 'never a duplicate of an execution id');
        }
    }

    public function testReadTimeoutBoundsANonAnsweringJournal(): void
    {
        $this->bootApp();
        $journal = $this->journalConnection();
        $started = hrtime(true);
        try {
            $journal->fetchOne('SELECT SLEEP(12)');
            $outcome = 'answered';
        } catch (\Throwable $e) {
            $outcome = $e::class;
        }
        $elapsed = (hrtime(true) - $started) / 1e9;
        fwrite(\STDERR, \sprintf("read-timeout probe: outcome=%s elapsed=%.2fs\n", $outcome, $elapsed));
        self::assertNotSame('answered', $outcome, 'mysqlnd.net_read_timeout=5 around the journal connect');
        self::assertLessThan(9.0, $elapsed);
    }

    private function secondConnection(): Connection
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        \assert(\is_string($url));

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'mysqli' => 'mysqli']))->parse($url));
    }

    private static function text(mixed $value): string
    {
        if (!\is_scalar($value) && null !== $value) {
            self::fail('not a scalar database value');
        }

        return (string) $value;
    }

    private function countIn(Connection $connection, string $sql): int
    {
        $value = $connection->fetchOne($sql);

        return is_numeric($value) ? (int) $value : self::fail('no count');
    }

    /**
     * @param list<string> $tags
     */
    private function record(?string $messageId = null, ?string $label = null, array $tags = [], ?\DateTimeImmutable $finishedAt = null, ?int $runMs = 1): ExecutionRecord
    {
        return new ExecutionRecord(
            executionId: Uuid::v7(),
            traceId: Uuid::v7(),
            attempt: 1,
            messageClass: 'App\\Message',
            executionMode: ExecutionMode::Async,
            outcome: Outcome::Handled,
            finishedAt: $finishedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            messageId: $messageId,
            label: $label,
            tags: $tags,
            tagPath: \Vivace\MessengerInsightBundle\Metadata\Tags::path($tags),
            runMs: $runMs,
        );
    }
}
