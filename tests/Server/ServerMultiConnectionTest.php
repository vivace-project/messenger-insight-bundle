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
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Persistence\ConnectionRegistry;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;

/**
 * Multiple connections on MySQL and MariaDB with the driver of the run (pdo_mysql or mysqli): an
 * explicit dedicated journal next to two business connections and two entity managers. Concurrently open business
 * transactions, nested transactions (DBAL savepoints) and an explicit savepoint; the journal insert is visible from an
 * independent third session while both business transactions are open; a real loss of the journal session (KILL) is
 * recovered by reconnecting; business connections, their sessions and transaction states stay unchanged; after the
 * rollback of both business connections the journal rows remain.
 */
final class ServerMultiConnectionTest extends InsightTestCase
{
    protected function setUp(): void
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        if (!\is_string($url) || !str_starts_with($url, 'mysql')) {
            self::fail('Testsuite "server" requires MI_TEST_DATABASE_URL=mysql://... or mysqli://... (see CONTRIBUTING.md).');
        }
    }

    public function testJournalIndependentOfTwoBusinessConnectionsWithSavepointsAndAKilledJournalSession(): void
    {
        $this->bootApp(['second_connection' => true, 'insight' => ['journal' => ['connection' => 'journal_dedicated']]]);
        $doctrine = $this->service('doctrine');
        \assert($doctrine instanceof ConnectionRegistry);
        $first = $doctrine->getConnection('default');
        $second = $doctrine->getConnection('second');
        \assert($first instanceof Connection && $second instanceof Connection);
        $journal = $this->journalConnection();
        $observer = self::independentConnection();
        $sessions = [self::session($first), self::session($second)];

        $first->beginTransaction();
        $first->insert('business_row', ['id' => 'first-outer']);
        $first->beginTransaction(); // nested: DBAL savepoint
        $first->insert('business_row', ['id' => 'first-inner']);
        $second->beginTransaction();
        $second->createSavepoint('mi_sp');
        $second->insert('business_row', ['id' => 'second-sp']);

        $this->bus()->dispatch(new SyncMessage('multi-1'));
        self::assertSame(1, self::rowCount($observer, 'SELECT COUNT(*) FROM messenger_execution'), 'journal row visible from an independent session while both business transactions are open');
        self::assertSame(0, self::rowCount($observer, 'SELECT COUNT(*) FROM business_row'), 'business rows stay uncommitted');

        $journalSession = self::session($journal);
        $observer->executeStatement('KILL '.(int) $journalSession);
        $this->bus()->dispatch(new SyncMessage('multi-2'));
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        fwrite(\STDERR, \sprintf("\n[measurement] sessions business %s/%s, journal %s -> %s after KILL; journal errors %d, dropped %d\n", $sessions[0], $sessions[1], $journalSession, self::session($journal), $recorder->journalErrors, $recorder->journalDropped));
        self::assertSame(2, self::rowCount($observer, 'SELECT COUNT(*) FROM messenger_execution'), 'journal reconnected after the real session loss');
        self::assertNotSame($journalSession, self::session($journal), 'new journal session');

        self::assertSame([2, 1], [$first->getTransactionNestingLevel(), $second->getTransactionNestingLevel()], 'business transaction states unchanged');
        self::assertSame($sessions, [self::session($first), self::session($second)], 'business sessions unchanged (never closed or reconnected by Insight)');
        $second->rollbackSavepoint('mi_sp');
        self::assertSame(0, self::rowCount($second, "SELECT COUNT(*) FROM business_row WHERE id = 'second-sp'"), 'savepoint semantics intact');
        $second->rollBack();
        $first->rollBack();
        $first->rollBack();
        self::assertSame(0, self::rowCount($observer, 'SELECT COUNT(*) FROM business_row'), 'both business transactions rolled back');
        self::assertSame(2, self::rowCount($observer, 'SELECT COUNT(*) FROM messenger_execution'), 'journal rows remain after both rollbacks');
        $observer->close();
    }

    private static function independentConnection(): Connection
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        \assert(\is_string($url));

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'mysqli' => 'mysqli']))->parse($url));
    }

    private static function session(Connection $connection): string
    {
        $id = $connection->fetchOne('SELECT CONNECTION_ID()');

        return \is_scalar($id) ? (string) $id : '';
    }

    private static function rowCount(Connection $connection, string $sql): int
    {
        $value = $connection->fetchOne($sql);

        return is_numeric($value) ? (int) $value : -1;
    }
}
