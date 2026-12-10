<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Doctrine\DBAL\Connection;

/**
 * Wrapper class of the journal connection that fails the audit insert or the audit completion on
 * demand (simulated audit outage before and after a mutation).
 */
final class AuditFaultConnection extends Connection
{
    public static bool $failInsert = false;
    public static bool $failUpdate = false;
    public static int $audits = 0;
    /** statements on messenger_schedule_pause fail (pause store outage) */
    public static bool $failPause = false;
    /** database attempts on the pause table while failPause is set */
    public static int $pauseFailures = 0;
    /** every statement on messenger_execution fails (journal not readable) */
    public static bool $failExecutions = false;
    /** only deletions on messenger_execution fail */
    public static bool $failExecutionDelete = false;

    /** a DELETE on messenger_execution is executed, then the connection is reported lost (outcome unknown) */
    public static bool $lostAfterExecutionDelete = false;
    /** the lost connection arrives as the MySQL client error 2013 that DBAL does not map to ConnectionLost */
    public static bool $lostAsClientError = false;
    /**
     * as on a real server, the native handle is dead after a client error 2013 until the connection is closed:
     * the next statement fails with "server has gone away" (2006, ConnectionLost) and DBAL closes the connection then
     */
    public static bool $broken = false;
    /** execution DELETEs that are still confirmed before the connection is reported lost */
    public static int $confirmedExecutionDeletes = 0;
    /** queries matching this pattern fail once $queryFailuresAfter matching queries succeeded */
    public static ?string $failQueryPattern = null;
    public static int $queryFailuresAfter = 0;
    public static int $matchingQueries = 0;

    public static function reset(): void
    {
        self::$failInsert = self::$failUpdate = self::$failPause = self::$failExecutions = self::$failExecutionDelete = self::$lostAfterExecutionDelete = false;
        self::$audits = 0;
        self::$pauseFailures = 0;
        self::$failQueryPattern = null;
        self::$queryFailuresAfter = 0;
        self::$matchingQueries = 0;
        self::$confirmedExecutionDeletes = 0;
        self::$lostAsClientError = false;
        self::$broken = false;
    }

    public function close(): void
    {
        self::$broken = false;
        parent::close();
    }

    /**
     * A statement on the dead handle after a client error 2013: fails like a real server and closes, as DBAL does.
     */
    private function failIfBroken(): void
    {
        if (self::$broken) {
            $this->close();
            $driver = new class('simulated server has gone away', 'HY000', 2006) extends \Doctrine\DBAL\Driver\AbstractException { };

            throw new \Doctrine\DBAL\Exception\ConnectionLost($driver, null);
        }
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?\Doctrine\DBAL\Cache\QueryCacheProfile $qcp = null): \Doctrine\DBAL\Result
    {
        $this->failIfBroken();
        if (self::$failPause && str_contains($sql, 'messenger_schedule_pause')) {
            ++self::$pauseFailures;
            throw new \Doctrine\DBAL\Exception\InvalidArgumentException('simulated pause store outage');
        }
        if (self::$failExecutions && str_contains($sql, 'messenger_execution')) {
            throw new \Doctrine\DBAL\Exception\InvalidArgumentException('simulated journal outage');
        }
        if (null !== self::$failQueryPattern && 1 === preg_match(self::$failQueryPattern, $sql) && ++self::$matchingQueries > self::$queryFailuresAfter) {
            throw new \Doctrine\DBAL\Exception\InvalidArgumentException('simulated read failure');
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->failIfBroken();
        if (self::$failPause && str_contains($sql, 'messenger_schedule_pause')) {
            ++self::$pauseFailures;
            throw new \Doctrine\DBAL\Exception\InvalidArgumentException('simulated pause store outage');
        }
        if (str_contains($sql, 'messenger_execution') && (self::$failExecutions || (self::$failExecutionDelete && str_starts_with(ltrim($sql), 'DELETE')))) {
            throw new \Doctrine\DBAL\Exception\InvalidArgumentException('simulated journal outage');
        }

        $affected = parent::executeStatement($sql, $params, $types);
        if (self::$lostAfterExecutionDelete && str_contains($sql, 'messenger_execution') && str_starts_with(ltrim($sql), 'DELETE')) {
            if (self::$confirmedExecutionDeletes > 0) {
                --self::$confirmedExecutionDeletes;

                return $affected;
            }
            $driver = new class('simulated lost connection after the statement', 'HY000', 2013) extends \Doctrine\DBAL\Driver\AbstractException { };

            if (self::$lostAsClientError) {
                self::$broken = true;

                throw new \Doctrine\DBAL\Exception\DriverException($driver, null);
            }
            $this->close(); // DBAL closes the connection on ConnectionLost

            throw new \Doctrine\DBAL\Exception\ConnectionLost($driver, null);
        }

        return $affected;
    }

    public function insert(string $table, array $data, array $types = []): int|string
    {
        $this->failIfBroken();
        if ('messenger_audit' === $table) {
            ++self::$audits;
            if (self::$failInsert) {
                throw new \RuntimeException('simulated audit insert failure');
            }
        }

        return parent::insert($table, $data, $types);
    }

    public function update(string $table, array $data, array $criteria = [], array $types = []): int|string
    {
        $this->failIfBroken();
        if ('messenger_audit' === $table && self::$failUpdate) {
            throw new \RuntimeException('simulated audit update failure');
        }

        return parent::update($table, $data, $criteria, $types);
    }
}
