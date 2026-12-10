<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\ServerVersionProvider;
use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Journal\JournalSessionMiddleware;

/**
 * Journal time budgets: connect timeout per connection, read timeout only
 * around the journal connect, lock wait timeout per session; other drivers unchanged. Effect on a real server:
 * the server suite.
 *
 * Proves [test-plan/TM-07]
 */
final class JournalSessionMiddlewareTest extends TestCase
{
    public function testPdoMySqlGetsTheBudgetsOnlyForThisConnection(): void
    {
        $before = \ini_get('mysqlnd.net_read_timeout');
        $driver = new RecordingDriver();
        $connection = (new JournalSessionMiddleware(2, 5, 3))->wrap($driver)->connect(['driver' => 'pdo_mysql']);
        $driverOptions = $driver->params['driverOptions'] ?? null;
        self::assertIsArray($driverOptions);
        self::assertSame(2, $driverOptions[\PDO::ATTR_TIMEOUT]);
        self::assertSame('5', $driver->readTimeoutDuringConnect, 'read timeout set while this connection is created');
        self::assertSame($before, \ini_get('mysqlnd.net_read_timeout'), 'process-wide setting restored immediately');
        self::assertInstanceOf(RecordingConnection::class, $connection);
        self::assertSame(['SET SESSION innodb_lock_wait_timeout = 3'], $connection->executed);
    }

    public function testExistingApplicationOptionWinsAndOtherDriversStayUnchanged(): void
    {
        $driver = new RecordingDriver();
        (new JournalSessionMiddleware(2, 5, 3))->wrap($driver)->connect(['driver' => 'pdo_mysql', 'driverOptions' => [\PDO::ATTR_TIMEOUT => 9]]);
        $driverOptions = $driver->params['driverOptions'] ?? null;
        self::assertIsArray($driverOptions);
        self::assertSame(9, $driverOptions[\PDO::ATTR_TIMEOUT]);
        $sqlite = new RecordingDriver();
        $connection = (new JournalSessionMiddleware(2, 5, 3))->wrap($sqlite)->connect(['driver' => 'pdo_sqlite']);
        self::assertSame(['driver' => 'pdo_sqlite'], $sqlite->params);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        self::assertSame([], $connection->executed);
    }
}

final class RecordingDriver implements Driver
{
    /** @var array<string, mixed> */
    public array $params = [];
    public string|false $readTimeoutDuringConnect = false;

    public function connect(#[\SensitiveParameter] array $params): DriverConnection
    {
        $this->params = $params;
        $this->readTimeoutDuringConnect = \ini_get('mysqlnd.net_read_timeout');

        return new RecordingConnection();
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
    {
        return new MySQL84Platform();
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        throw new \LogicException('not used');
    }
}

final class RecordingConnection implements DriverConnection
{
    /** @var list<string> */
    public array $executed = [];

    public function prepare(string $sql): Driver\Statement
    {
        throw new \LogicException('not used');
    }

    public function query(string $sql): Driver\Result
    {
        throw new \LogicException('not used');
    }

    public function quote(string $value): string
    {
        return "'".$value."'";
    }

    public function exec(string $sql): int
    {
        $this->executed[] = $sql;

        return 0;
    }

    public function lastInsertId(): int
    {
        return 0;
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function getServerVersion(): string
    {
        return '8.4.5';
    }

    public function getNativeConnection(): \stdClass
    {
        return new \stdClass();
    }
}
