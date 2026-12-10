<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;

/**
 * DBAL wrapper connection with a fault plan for journal inserts (wrapperClass approach): simulates deadlocks,
 * a lost connection before or after the server executed the insert (ambiguous outcome) and generic driver errors.
 * Simulation, not a real server failure.
 *
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
class FaultyConnection extends Connection
{
    /** @var list<string> actions: deadlock, lost_before, lost_after, driver_error, unique, data_error, conversion, unexpected */
    public static array $plan = [];
    public static int $journalInserts = 0;
    /** further connects that fail (simulated server not reachable) */
    public static int $failConnects = 0;
    public static int $connectAttempts = 0;
    /** the verification query of a unique conflict fails (no answer) */
    public static bool $failVerification = false;
    /**
     * as on a real server, the native handle is dead after a client error 2013 until the connection is closed: the next
     * statement fails with "server has gone away" (2006, ConnectionLost) and DBAL closes the connection then.
     */
    public static bool $broken = false;

    public static function reset(): void
    {
        self::$plan = [];
        self::$journalInserts = 0;
        self::$failConnects = 0;
        self::$connectAttempts = 0;
        self::$failVerification = false;
        self::$broken = false;
    }

    public function close(): void
    {
        self::$broken = false;
        parent::close();
    }

    private function failIfBroken(): void
    {
        if (self::$broken) {
            $this->close();

            throw new ConnectionLost(new class('simulated server has gone away', 'HY000', 2006) extends AbstractException { }, null);
        }
    }

    protected function connect(): DriverConnection
    {
        if (!$this->isConnected()) {
            ++self::$connectAttempts;
            if (self::$failConnects > 0) {
                --self::$failConnects;

                throw new ConnectionException(new class('simulated connect failure', 'HY000', 2002) extends AbstractException { }, null);
            }
        }

        return parent::connect();
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     *
     * @phpstan-param WrapperParameterTypeArray $types
     */
    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        $this->failIfBroken();
        if (self::$failVerification && str_starts_with($sql, 'SELECT trace_id, attempt')) {
            throw new ConnectionLost(new class('simulated lost verification', null, 2013) extends AbstractException { }, null);
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     *
     * @phpstan-param WrapperParameterTypeArray $types
     */
    private function executeThenLose(string $sql, array $params, array $types, AbstractException $driver): never
    {
        parent::executeStatement($sql, $params, $types);

        throw new ConnectionLost($driver, null);
    }

    /**
     * The MySQL client error 2013 (lost connection during the query) that DBAL reports as a plain driver error.
     *
     * @param list<mixed>|array<string, mixed> $params
     *
     * @phpstan-param WrapperParameterTypeArray $types
     */
    private function executeThenLoseAsClientError(string $sql, array $params, array $types): never
    {
        parent::executeStatement($sql, $params, $types);
        self::$broken = true;

        throw new DriverException(new class('simulated lost connection during the query', 'HY000', 2013) extends AbstractException { }, null);
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     *
     * @phpstan-param WrapperParameterTypeArray $types
     */
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->failIfBroken();
        if (!str_starts_with($sql, 'INSERT INTO messenger_execution')) {
            return parent::executeStatement($sql, $params, $types);
        }
        ++self::$journalInserts;
        $action = array_shift(self::$plan);
        $driver = new class('simulated', null, 2006) extends AbstractException {
        };

        return match ($action) {
            null => parent::executeStatement($sql, $params, $types),
            'deadlock' => throw new DeadlockException($driver, null),
            'lost_before' => throw new ConnectionLost($driver, null),
            'lost_after' => $this->executeThenLose($sql, $params, $types, $driver),
            'lost_after_client_error' => $this->executeThenLoseAsClientError($sql, $params, $types),
            'driver_error' => throw new DriverException($driver, null),
            'driver_error_with_values' => throw new DriverException(new class("Duplicate entry 'SECRET-label' for key 'label'", 'HY000', 1062) extends AbstractException { }, null),
            'unique' => throw new UniqueConstraintViolationException(new class('simulated duplicate', '23000', 1062) extends AbstractException { }, null),
            'data_error' => throw new DriverException(new class('simulated data too long', '22001', 1406) extends AbstractException { }, null),
            'conversion' => throw ValueNotConvertible::new('x', 'uuid'),
            'unexpected' => throw new \RuntimeException('simulated unexpected error'),
            default => throw new \LogicException('unknown action '.$action),
        };
    }
}
