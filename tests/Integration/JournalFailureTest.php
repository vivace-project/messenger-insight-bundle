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
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MemoryLogger;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\RecordedEventListeners;

/**
 * Fail-open, circuit breaker and independent journal connection in the real flow. SQLite simulation of a journal outage
 * (dropped table); real
 * server outages are part of the server suite.
 *
 * Proves [test-plan/TM-07, TM-08]
 */
final class JournalFailureTest extends InsightTestCase
{
    public function testJournalOutageKeepsTheBusinessOutcomeAndOpensTheBreaker(): void
    {
        $this->bootApp();
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        for ($i = 1; $i <= 5; ++$i) {
            $this->bus()->dispatch(new AsyncMessage('outage-'.$i));
        }
        $tester = $this->consume(['async'], 5);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'all messages processed and acknowledged: no reprocessing because of the journal');
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        self::assertSame(CircuitBreaker::OPEN, $recorder->breaker()->state(), 'opened after three consecutive failures');
        self::assertSame(5, $recorder->journalDropped);
        self::assertSame(3, $recorder->journalErrors, 'no further connection attempts while open');
        self::assertSame(2, $recorder->breaker()->skipped);
        $listeners = $this->service(RecordedEventListeners::class);
        \assert($listeners instanceof RecordedEventListeners);
        self::assertSame([], $listeners->events, 'no ExecutionRecordedEvent without persistence');
        $logger = $this->service('logger');
        \assert($logger instanceof MemoryLogger);
        $logged = json_encode($logger->records, \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('journal record not persisted', $logged);
        self::assertStringNotContainsString('SECRET', $logged, 'fallback log without messages or payloads');
    }

    /**
     * A logger that throws in Insight's diagnostic paths (journal drops, breaker transitions) changes
     * neither the business outcome nor the counters, in the worker path and in the synchronous dispatch path.
     */
    public function testFailingLoggerNeverChangesTheBusinessOutcome(): void
    {
        $this->bootApp();
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        touch($this->stateDir().'/logger-throws');
        for ($i = 1; $i <= 4; ++$i) {
            $this->bus()->dispatch(new AsyncMessage('logger-'.$i, writeBusinessRow: true));
        }
        $tester = $this->consume(['async'], 4);
        self::assertSame(0, $tester->getStatusCode());
        $this->bus()->dispatch(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage('logger-sync'));
        self::assertSame(4, $this->countRows("SELECT COUNT(*) FROM business_row WHERE id LIKE 'logger-%'"));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages'), 'acknowledged, no retry because of the logger');
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        self::assertSame(5, $recorder->journalDropped, 'every drop counted although logging failed');
        self::assertSame(CircuitBreaker::OPEN, $recorder->breaker()->state());
        self::assertSame(0, $recorder->logEntries, 'no entry reached the failing logger');
        $logger = $this->service('logger');
        \assert($logger instanceof MemoryLogger);
        self::assertGreaterThanOrEqual(2, $logger->thrown, 'the logger really failed (drop entry and breaker transition)');
    }

    public function testAutoJournalConnectionIsIndependentOfTheBusinessConnection(): void
    {
        $this->bootApp();
        $journal = $this->journalConnection();
        $business = $this->businessConnection();
        self::assertNotSame($journal, $business, 'own connection object, own session');
        $business->beginTransaction();
        self::assertFalse($journal->isTransactionActive());
        $business->rollBack();
        $registry = $this->service('mi_test.doctrine');
        \assert($registry instanceof \Doctrine\Persistence\ManagerRegistry);
        self::assertSame('default', $registry->getDefaultConnectionName(), 'the application default connection is unchanged');
        self::assertInstanceOf(Connection::class, $registry->getConnection('messenger_insight_journal'));
    }

    public function testExplicitJournalConnectionMustNotBeTheBusinessConnection(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('default business connection');
        $this->bootApp(['insight' => ['journal' => ['connection' => 'default']], 'no_schema' => true]);
    }
}
