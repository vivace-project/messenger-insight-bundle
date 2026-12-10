<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ConnectionRegistry;

/**
 * Read-only snapshot of the DBAL transaction nesting level per Doctrine connection (connection-level snapshots; no own
 * transaction instrumentation; no DBAL middleware). Determines which enclosing transactions decide
 * the durability of a synchronous execution.
 *
 * @internal
 */
final class TransactionLevels
{
    /**
     * @param list<string> $ignored connection names never relevant (the journal connection)
     */
    public function __construct(
        private readonly ?ConnectionRegistry $registry = null,
        private readonly array $ignored = [],
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function snapshot(): array
    {
        if (null === $this->registry) {
            return [];
        }
        $levels = [];
        foreach ($this->registry->getConnectionNames() as $name => $serviceId) {
            if (\in_array($name, $this->ignored, true)) {
                continue;
            }
            $connection = $this->registry->getConnection($name);
            if ($connection instanceof Connection) {
                $levels[$name] = $connection->getTransactionNestingLevel();
            }
        }

        return $levels;
    }

    /**
     * Connections whose enclosing transaction decides whether the execution's work becomes durable: connections the
     * execution's own stack raised although they were already in a transaction at entry (own work = savepoint inside
     * it); if the own stack opened nothing, conservatively every connection that was in a transaction at entry. A
     * connection raised from 0 is an own top-level transaction committed by the execution itself.
     *
     * @param array<string, int> $atEntry
     * @param array<string, int> $atStart
     *
     * @return array<string, int> connection name => nesting level at entry
     */
    public static function dependencies(array $atEntry, array $atStart): array
    {
        $raised = array_filter($atStart, static fn (int $level, string $name): bool => $level > ($atEntry[$name] ?? 0), \ARRAY_FILTER_USE_BOTH);
        $candidates = [] !== $raised ? array_intersect_key($atEntry, $raised) : $atEntry;

        return array_filter($candidates, static fn (int $level): bool => $level > 0);
    }

    /**
     * @param array<string, int> $dependencies
     */
    public function anyOpen(array $dependencies): bool
    {
        if ([] === $dependencies) {
            return false;
        }
        $now = $this->snapshot();
        foreach ($dependencies as $name => $level) {
            if (($now[$name] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the transaction level that contained the execution's work has ended.
     *
     * @param array<string, int> $dependencies
     */
    public function anyEnded(array $dependencies): bool
    {
        if ([] === $dependencies) {
            return false;
        }
        $now = $this->snapshot();
        foreach ($dependencies as $name => $level) {
            if (($now[$name] ?? 0) < $level) {
                return true;
            }
        }

        return false;
    }
}
