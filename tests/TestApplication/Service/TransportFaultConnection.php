<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException;
use Doctrine\DBAL\Result;

/**
 * Wrapper class of a business connection that injects failures into the native Doctrine
 * transport on demand - a failing or ineffective DELETE of a stored message (ack/reject), failing reads after such a
 * DELETE (re-read of a removal) and an uncontrolled transaction left open by the send of a copy.
 */
final class TransportFaultConnection extends Connection
{
    /** next DELETE on messenger_messages: 'fail' throws a DBAL exception (natively a TransportException), 'ignore' deletes nothing */
    public static ?string $delete = null;
    /** the next INSERT into messenger_messages leaves a transaction open that the action does not control */
    public static bool $openTransactionOnInsert = false;
    private static bool $failReadsAfterDelete = false;
    private static bool $deleted = false;

    public static function reset(): void
    {
        self::$delete = null;
        self::$openTransactionOnInsert = self::$failReadsAfterDelete = self::$deleted = false;
    }

    /** reads of messenger_messages fail once the next DELETE on it has run */
    public static function failReadsAfterTheNextDelete(): void
    {
        self::$failReadsAfterDelete = true;
        self::$deleted = false;
    }

    public function delete(string $table, array $criteria = [], array $types = []): int|string
    {
        if ('messenger_messages' === $table) {
            self::$deleted = true;
            $mode = self::$delete;
            self::$delete = null;
            if ('fail' === $mode) {
                throw new InvalidArgumentException('simulated delete failure');
            }
            if ('ignore' === $mode) {
                return 0;
            }
        }

        return parent::delete($table, $criteria, $types);
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        if (self::$failReadsAfterDelete && self::$deleted && str_contains($sql, 'messenger_messages')) {
            throw new InvalidArgumentException('simulated read failure');
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (self::$openTransactionOnInsert && str_starts_with(ltrim($sql), 'INSERT INTO messenger_messages')) {
            self::$openTransactionOnInsert = false;
            // opened before the insert (e.g. by a listener during the send): the copy is not committed when the dispatch
            // returns. Not after it: on MySQL the SAVEPOINT statement would reset the last insert id the native
            // transport reads next (it then throws, a different case).
            $this->beginTransaction();
        }

        return parent::executeStatement($sql, $params, $types);
    }
}
