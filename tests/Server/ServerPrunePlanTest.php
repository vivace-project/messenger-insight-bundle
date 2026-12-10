<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Server;

use Doctrine\DBAL\Connection;
use Vivace\MessengerInsightBundle\Retention\JournalPruner;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * The DELETE statement of the pruner on the real server with the complete product index set: a statement with
 * JournalPruner::MAX_IDS_PER_DELETE ids may use the primary key and raises no warning of the range optimizer. MySQL
 * builds a range tree for the id list in every index (each secondary index carries the primary key) and gives up the
 * range access above its memory limit, which made a DELETE of 5000 ids scan and lock the whole table; that plan is
 * only reported here.
 *
 * Proves [test-plan/TM-78]
 */
final class ServerPrunePlanTest extends InsightTestCase
{
    use JournalRows;

    protected function setUp(): void
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        if (!\is_string($url) || !str_starts_with($url, 'mysql')) {
            self::fail('Testsuite "server" requires MI_TEST_DATABASE_URL=mysql://... or mysqli://... (see CONTRIBUTING.md).');
        }
    }

    public function testADeleteStatementOfThePrunerCanUseThePrimaryKey(): void
    {
        $this->bootApp();
        for ($i = 0; $i < 20; ++$i) {
            $this->record(new \DateTimeImmutable('-20 days'), label: 'plan'.$i);
        }
        $connection = $this->journalConnection();
        $connection->fetchAllAssociative('ANALYZE TABLE messenger_execution');

        $chunk = self::plan($connection, JournalPruner::MAX_IDS_PER_DELETE);
        $long = self::plan($connection, 5000);
        fwrite(\STDERR, \sprintf("\n[measurement] DELETE plan with %d ids: %s; with 5000 ids: %s\n", JournalPruner::MAX_IDS_PER_DELETE, json_encode($chunk, \JSON_THROW_ON_ERROR), json_encode($long, \JSON_THROW_ON_ERROR)));

        self::assertStringContainsString('PRIMARY', $chunk['possible_keys'], 'the primary key is a possible access path');
        self::assertSame([], $chunk['warnings'], 'no range optimizer warning');
    }

    /**
     * @return array{type: string, key: string, possible_keys: string, warnings: list<string>}
     */
    private static function plan(Connection $connection, int $ids): array
    {
        $rows = $connection->fetchAllAssociative('EXPLAIN DELETE FROM messenger_execution WHERE id IN ('.implode(',', range(1, $ids)).')');
        $warnings = [];
        foreach (self::warnings($connection) as $warning) {
            if ('1003' !== self::text($warning['Code'] ?? null)) { // 1003: the rewritten statement, no warning
                $warnings[] = self::text($warning['Code'] ?? null).' '.self::text($warning['Message'] ?? null);
            }
        }
        $row = $rows[0] ?? [];

        return ['type' => self::text($row['type'] ?? null), 'key' => self::text($row['key'] ?? null), 'possible_keys' => self::text($row['possible_keys'] ?? null), 'warnings' => $warnings];
    }

    /**
     * SHOW WARNINGS over the native connection: MySQL refuses it in the prepared statement protocol of mysqli.
     *
     * @return list<array<mixed>>
     */
    private static function warnings(Connection $connection): array
    {
        $native = $connection->getNativeConnection();
        if ($native instanceof \mysqli) {
            $result = $native->query('SHOW WARNINGS');

            return $result instanceof \mysqli_result ? array_values($result->fetch_all(\MYSQLI_ASSOC)) : [];
        }
        if ($native instanceof \PDO) {
            $statement = $native->query('SHOW WARNINGS');

            return false === $statement ? [] : array_values(array_filter($statement->fetchAll(\PDO::FETCH_ASSOC), \is_array(...)));
        }

        return [];
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
