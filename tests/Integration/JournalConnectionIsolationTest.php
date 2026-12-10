<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ConnectionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\WrapperConnection;
use Vivace\MessengerInsightBundle\VivaceMessengerInsightBundle;

/**
 * The journal connection with two business connections and two
 * entity managers. An explicit journal connection must be dedicated (neither the default connection nor the
 * connection of any entity manager); an existing configuration under the automatic journal connection name is a
 * conflict; the derived journal connection does not inherit logging, profiling, persistence, replicas or a wrapper
 * class; business connections and their transactions stay untouched.
 */
final class JournalConnectionIsolationTest extends InsightTestCase
{
    public function testJournalOnTheConnectionOfASecondEntityManagerIsRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('used by the entity manager "second"');
        $this->bootApp(['second_connection' => true, 'insight' => ['journal' => ['connection' => 'second']], 'no_schema' => true]);
    }

    public function testAnExistingConnectionUnderTheAutomaticJournalNameIsAConflict(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(VivaceMessengerInsightBundle::JOURNAL_CONNECTION);
        $this->bootApp(['second_connection' => true, 'extensions' => ['doctrine' => ['dbal' => ['connections' => [VivaceMessengerInsightBundle::JOURNAL_CONNECTION => ['url' => 'sqlite:///:memory:']]]]], 'no_schema' => true]);
    }

    public function testDedicatedJournalWithTwoBusinessConnectionsAndOpenTransactions(): void
    {
        $this->bootApp(['second_connection' => true, 'insight' => ['journal' => ['connection' => 'journal_dedicated']]]);
        $doctrine = $this->service('doctrine');
        \assert($doctrine instanceof ConnectionRegistry);
        $first = $doctrine->getConnection('default');
        $second = $doctrine->getConnection('second');
        \assert($first instanceof Connection && $second instanceof Connection);
        $journal = $this->journalConnection();
        self::assertNotSame($first, $journal);
        self::assertNotSame($second, $journal);
        $first->beginTransaction();
        $second->beginTransaction();
        $second->beginTransaction();
        $this->bus()->dispatch(new SyncMessage('two-connections'));
        try {
            $this->bus()->dispatch(new SyncMessage('two-connections-fail', fail: true));
        } catch (HandlerFailedException) {
        }
        self::assertSame([1, 2], [$first->getTransactionNestingLevel(), $second->getTransactionNestingLevel()], 'business transactions untouched');
        self::assertTrue($first->isConnected() && $second->isConnected());
        $first->rollBack();
        $second->rollBack();
        $second->rollBack();
        self::assertSame(2, $this->countIn($journal, 'SELECT COUNT(*) FROM messenger_execution'), 'journal persisted independently of both rolled back business transactions');
        // journal outage and reconnection: the business connections are not affected
        $journal->close();
        $this->bus()->dispatch(new SyncMessage('after-reconnect'));
        self::assertSame(3, $this->countIn($journal, 'SELECT COUNT(*) FROM messenger_execution'));
        self::assertSame(0, $first->getTransactionNestingLevel());
    }

    public function testDerivedJournalConnectionDoesNotInheritLoggingProfilingOrPersistence(): void
    {
        $this->bootApp(['extensions' => ['doctrine' => ['dbal' => ['logging' => true, 'profiling' => true, 'persistent' => true]]], 'no_schema' => true]);
        \assert(null !== $this->kernel);
        $connections = $this->kernel->getContainer()->getParameter('doctrine.connections');
        self::assertIsArray($connections);
        self::assertArrayHasKey(VivaceMessengerInsightBundle::JOURNAL_CONNECTION, $connections);
        $journal = $this->journalConnection();
        $params = $journal->getParams();
        self::assertFalse((bool) ($params['persistent'] ?? false), 'a persistent connection could share the session with the business connection');
        self::assertFalse($this->container()->has('doctrine.dbal.logging_middleware.'.VivaceMessengerInsightBundle::JOURNAL_CONNECTION), 'no logging middleware on the journal');
        self::assertFalse($this->container()->has('doctrine.dbal.debug_middleware.'.VivaceMessengerInsightBundle::JOURNAL_CONNECTION), 'no profiling middleware on the journal');
        self::assertTrue($this->container()->has('doctrine.dbal.logging_middleware.default') || $this->container()->has('doctrine.dbal.debug_middleware.default'), 'precondition: the business connection logs (setting of the application unchanged)');
    }

    /**
     * The derived journal connection does not inherit PDO::ATTR_PERSISTENT from the
     * driver options of the source connection either.
     */
    public function testDerivedJournalConnectionDropsThePersistentDriverOption(): void
    {
        $this->bootApp(['extensions' => ['doctrine' => ['dbal' => ['options' => [\PDO::ATTR_PERSISTENT => true]]]], 'no_schema' => true]);
        $business = $this->businessConnection()->getParams()['driverOptions'] ?? [];
        $journal = $this->journalConnection()->getParams()['driverOptions'] ?? [];
        self::assertIsArray($business);
        self::assertIsArray($journal);
        self::assertTrue((bool) ($business[\PDO::ATTR_PERSISTENT] ?? false), 'precondition: the business connection is persistent');
        self::assertArrayNotHasKey(\PDO::ATTR_PERSISTENT, $journal, 'the journal never shares a persistent server session');
    }

    public function testNoJournalStatementWithParametersReachesTheDoctrineLog(): void
    {
        $this->bootApp(['extensions' => ['doctrine' => ['dbal' => ['logging' => true]]]]);
        $logger = $this->service('logger');
        \assert($logger instanceof \Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MemoryLogger);
        $logger->records = [];
        $this->bus()->dispatch(new \Symfony\Component\Messenger\Envelope(new SyncMessage('log-marker'), [new \Vivace\MessengerInsightBundle\Stamp\LabelStamp('MARKER-label-q03')]));
        $this->businessConnection()->fetchOne("SELECT 'business-query'");
        self::assertSame(1, $this->countIn($this->journalConnection(), 'SELECT COUNT(*) FROM messenger_execution'), 'journal written');
        $after = $this->service('logger'); // read again after the dispatch (the records changed meanwhile)
        \assert($after instanceof \Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MemoryLogger);
        $sql = [];
        foreach ($after->records as $record) {
            $statement = $record['context']['sql'] ?? null;
            $sql[] = \is_string($statement) ? $statement : '';
        }
        self::assertNotSame([], array_filter($sql, static fn (string $q): bool => str_contains($q, 'business-query')), 'precondition: the business connection logs its statements');
        self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'messenger_execution'))), 'no journal statement in the Doctrine log');
        self::assertStringNotContainsString('MARKER-label-q03', (string) json_encode($after->records));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function aliasedConnections(): iterable
    {
        yield 'journal service aliased to the default connection' => [['doctrine.dbal.journal_dedicated_connection' => 'doctrine.dbal.default_connection'], 'shares its connection service'];
        yield 'journal service aliased to the connection of the second entity manager' => [['doctrine.dbal.journal_dedicated_connection' => 'doctrine.dbal.second_connection'], 'shares its connection service'];
        yield 'chain of aliases to the default connection' => [['mi_test.alias_a' => 'doctrine.dbal.default_connection', 'mi_test.alias_b' => 'mi_test.alias_a', 'doctrine.dbal.journal_dedicated_connection' => 'mi_test.alias_b'], 'shares its connection service'];
        yield 'business connection service aliased to the journal connection' => [['doctrine.dbal.second_connection' => 'doctrine.dbal.journal_dedicated_connection'], 'shares its connection service with the Doctrine connection "second"'];
    }

    /**
     * An entity manager that reaches the journal connection only through an indirect alias (not a Doctrine
     * connection name) is detected as well.
     */
    /**
     * Final mutation run (X5): the default business connection is rejected as explicit journal even when no entity
     * manager uses it (the entity manager check would not catch it).
     */
    public function testDefaultConnectionAsExplicitJournalIsRejectedEvenWithoutAnEntityManager(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is the default business connection');
        $this->bootApp(['second_connection' => true, 'entity_manager_connections' => ['default' => 'doctrine.dbal.second_connection'], 'insight' => ['journal' => ['connection' => 'default']], 'no_schema' => true]);
    }

    public function testEntityManagerReachingTheJournalThroughAnIndirectAliasIsRejected(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('used by the entity manager "second"');
        $this->bootApp(['second_connection' => true, 'connection_aliases' => ['mi_test.indirect_a' => 'doctrine.dbal.journal_dedicated_connection', 'mi_test.indirect_b' => 'mi_test.indirect_a'], 'entity_manager_connections' => ['second' => 'mi_test.indirect_b'], 'insight' => ['journal' => ['connection' => 'journal_dedicated']], 'no_schema' => true]);
    }

    /**
     * Independence is judged on the resolved connection services, not on service id strings.
     *
     * @param array<string, string> $aliases
     */
    #[DataProvider('aliasedConnections')]
    public function testJournalSharingAConnectionThroughAliasesIsRejected(array $aliases, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $this->bootApp(['second_connection' => true, 'connection_aliases' => $aliases, 'insight' => ['journal' => ['connection' => 'journal_dedicated']], 'no_schema' => true]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unsafeExplicitJournals(): iterable
    {
        yield 'persistent connection' => [['persistent' => true], 'persistent'];
        yield 'persistent PDO driver option' => [['options' => [\PDO::ATTR_PERSISTENT => true]], 'persistent'];
        yield 'auto-commit disabled' => [['auto_commit' => false], 'auto-commit'];
        yield 'primary/read-replica connection' => [['replicas' => ['replica1' => ['url' => 'sqlite:///:memory:']]], 'replica'];
    }

    /**
     * The safety conditions of the journal connection (own server session; independent single-statement inserts on one
     * primary connection) are enforced for explicit connections at container build.
     *
     * @param array<string, mixed> $settings
     */
    #[DataProvider('unsafeExplicitJournals')]
    public function testUnsafeExplicitJournalConnectionIsRejected(array $settings, string $message): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $this->bootApp(['second_connection' => true, 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['journal_dedicated' => $settings]]]], 'insight' => ['journal' => ['connection' => 'journal_dedicated']], 'no_schema' => true]);
    }

    public function testBusinessConnectionSettingsStayUntouched(): void
    {
        $this->bootApp(['second_connection' => true, 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['second' => ['persistent' => true, 'auto_commit' => false]]]]], 'insight' => ['journal' => ['connection' => 'journal_dedicated']], 'no_schema' => true]);
        $doctrine = $this->service('doctrine');
        \assert($doctrine instanceof ConnectionRegistry);
        $second = $doctrine->getConnection('second');
        \assert($second instanceof Connection);
        self::assertTrue((bool) ($second->getParams()['persistent'] ?? false), 'business connection keeps its persistent setting');
        self::assertFalse($second->isAutoCommit(), 'business connection keeps its auto-commit setting');
        self::assertNotSame($second, $this->journalConnection());
    }

    /**
     * An application-specific wrapper class on an explicit journal connection is not rejected: it cannot be judged at
     * container build and is the application's responsibility (documented).
     */
    public function testExplicitJournalWithAnApplicationWrapperClassIsAcceptedAndDocumented(): void
    {
        $this->bootApp(['second_connection' => true, 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['journal_dedicated' => ['wrapper_class' => WrapperConnection::class]]]]], 'insight' => ['journal' => ['connection' => 'journal_dedicated']], 'no_schema' => true]);
        self::assertInstanceOf(WrapperConnection::class, $this->journalConnection());
    }

    private function countIn(Connection $connection, string $sql): int
    {
        $value = $connection->fetchOne($sql);

        return is_numeric($value) ? (int) $value : -1;
    }
}
