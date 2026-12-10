<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;

/**
 * A connection lost while a statement was running: the statement may have reached the server and been committed, so
 * its outcome is unknown. DBAL maps only some client errors to ConnectionLost; the MySQL client errors 2013 (lost
 * connection during the query) and 2055 (the same with a system error) arrive as a plain DriverException, on MySQL
 * and MariaDB alike.
 *
 * @internal
 */
final class ConnectionErrors
{
    private const array LOST_DURING_STATEMENT = [2013, 2055];

    /**
     * Closes the connection after a loss during a statement: DBAL closes it only for ConnectionLost, while the native
     * handle is also dead after a client error 2013; the next statement (e.g. the audit completion) then reconnects
     * instead of failing on the dead handle.
     */
    public static function discard(Connection $connection): void
    {
        try {
            $connection->close();
        } catch (\Throwable) {
            // nothing left to close
        }
    }

    public static function lostDuringStatement(\Throwable $e): bool
    {
        return $e instanceof ConnectionLost || ($e instanceof DriverException && \in_array($e->getCode(), self::LOST_DURING_STATEMENT, true));
    }
}
