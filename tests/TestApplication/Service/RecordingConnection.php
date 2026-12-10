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
use Doctrine\DBAL\Result;

/**
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 *
 * Wrapper class of the journal connection that records the read statements of the backend
 * (SQL, parameters, types, duration) for the query plans and the database share of a request. Test application only.
 */
final class RecordingConnection extends Connection
{
    /** @var list<array{sql: string, params: list<mixed>|array<string, mixed>, types: WrapperParameterTypeArray, ms: float}> */
    public static array $statements = [];
    public static bool $enabled = true;
    /** read statements matching this pattern fail like a statement over the time budget */
    public static ?string $failPattern = null;

    public static function reset(): void
    {
        self::$statements = [];
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $start = hrtime(true);
        $affected = parent::executeStatement($sql, $params, $types);
        if (self::$enabled && 1 === preg_match('/^\s*DELETE\b/i', $sql)) {
            // the batch DELETE statements of a prune
            self::$statements[] = ['sql' => $sql, 'params' => $params, 'types' => $types, 'ms' => (hrtime(true) - $start) / 1e6];
        }

        return $affected;
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        if (null !== self::$failPattern && 1 === preg_match(self::$failPattern, $sql)) {
            throw new \Doctrine\DBAL\Exception\DriverException(new class('simulated: maximum statement execution time exceeded', 'HY000', 3024) extends \Doctrine\DBAL\Driver\AbstractException { }, null);
        }
        $start = hrtime(true);
        $result = parent::executeQuery($sql, $params, $types, $qcp);
        if (self::$enabled && 1 !== preg_match('/^\s*(EXPLAIN|SHOW|SELECT\s+(VERSION|@@|DATABASE))/i', $sql)) {
            self::$statements[] = ['sql' => $sql, 'params' => $params, 'types' => $types, 'ms' => (hrtime(true) - $start) / 1e6];
        }

        return $result;
    }

    /**
     * Executes a statement without recording it (query plans).
     *
     * @param list<mixed>|array<string, mixed> $params
     * @param WrapperParameterTypeArray        $types
     *
     * @return list<array<string, mixed>>
     */
    public function unrecorded(string $sql, array $params = [], array $types = []): array
    {
        $previous = self::$enabled;
        self::$enabled = false;
        try {
            return array_values($this->fetchAllAssociative($sql, $params, $types));
        } finally {
            self::$enabled = $previous;
        }
    }
}
