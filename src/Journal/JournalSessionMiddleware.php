<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * Time budgets of the journal connection only [tech-decisions/TD-103], applied through the public DBAL
 * driver middleware of DoctrineBundle (tag "doctrine.middleware" with the journal connection):
 *  - pdo_mysql: PDO::ATTR_TIMEOUT (connect timeout); mysqlnd.net_read_timeout is a process-wide INI setting read when
 *    the connection is created, so it is set only around this connect and restored immediately;
 *  - mysqli: MYSQLI_OPT_CONNECT_TIMEOUT / MYSQLI_OPT_READ_TIMEOUT;
 *  - MySQL/MariaDB: SET SESSION innodb_lock_wait_timeout after connecting.
 * Other drivers (SQLite test platform) stay unchanged. A hard runtime guarantee is not promised: not every driver
 * operation is interruptible (see the documentation of limitations).
 *
 * @internal
 */
final readonly class JournalSessionMiddleware implements Middleware
{
    public function __construct(
        private ?int $connectTimeout = 2,
        private ?int $readTimeout = 5,
        private ?int $lockWaitTimeout = 2,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        $connectTimeout = $this->connectTimeout;
        $readTimeout = $this->readTimeout;
        $lockWaitTimeout = $this->lockWaitTimeout;

        return new class($driver, $connectTimeout, $readTimeout, $lockWaitTimeout) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly ?int $connectTimeout, private readonly ?int $readTimeout, private readonly ?int $lockWaitTimeout)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                $driver = \is_string($params['driver'] ?? null) ? $params['driver'] : '';
                if ('pdo_mysql' === $driver) {
                    if (null !== $this->connectTimeout) {
                        $params['driverOptions'][\PDO::ATTR_TIMEOUT] ??= $this->connectTimeout;
                    }
                    $previous = null === $this->readTimeout ? false : \ini_get('mysqlnd.net_read_timeout');
                    if (false !== $previous) {
                        ini_set('mysqlnd.net_read_timeout', (string) $this->readTimeout);
                    }
                    try {
                        $connection = parent::connect($params);
                    } finally {
                        if (false !== $previous) {
                            ini_set('mysqlnd.net_read_timeout', $previous);
                        }
                    }
                } elseif ('mysqli' === $driver) {
                    if (null !== $this->connectTimeout) {
                        $params['driverOptions'][\MYSQLI_OPT_CONNECT_TIMEOUT] ??= $this->connectTimeout;
                    }
                    if (null !== $this->readTimeout) {
                        $params['driverOptions'][\MYSQLI_OPT_READ_TIMEOUT] ??= $this->readTimeout;
                    }
                    $connection = parent::connect($params);
                } else {
                    return parent::connect($params);
                }
                if (null !== $this->lockWaitTimeout) {
                    $connection->exec('SET SESSION innodb_lock_wait_timeout = '.max(1, $this->lockWaitTimeout));
                }

                return $connection;
            }
        };
    }
}
