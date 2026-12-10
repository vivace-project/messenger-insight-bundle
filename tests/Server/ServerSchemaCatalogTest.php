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
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Vivace\MessengerInsightBundle\Doctrine\PhysicalSchemaInspector;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * Physical data model of the three Insight tables on MySQL 8.4 / MariaDB >= 10.11, checked against the
 * server catalog (information_schema), not only through the Doctrine comparator. Expectations are derived from the
 * ORM mapping: column types and lengths, nullability, binary UUIDs (BINARY(16)), DATETIME(3) / DATETIME(0), BIGINT
 * durations, JSON semantics (MySQL: native JSON; MariaDB: LONGTEXT with a json_valid check), field collations (via
 * PhysicalSchemaInspector) and all approved indexes with their column order. Negative controls: deliberately wrong
 * physical properties are detected. A second schema diff of the Insight tables is empty.
 */
final class ServerSchemaCatalogTest extends InsightTestCase
{
    private const array TABLES = ['messenger_execution', 'messenger_schedule_pause', 'messenger_audit'];

    protected function setUp(): void
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        if (!\is_string($url) || !str_starts_with($url, 'mysql')) {
            self::fail('Testsuite "server" requires MI_TEST_DATABASE_URL=mysql://... or mysqli://... (see CONTRIBUTING.md).');
        }
    }

    public function testCatalogMatchesTheMappingForAllThreeTables(): void
    {
        $this->bootApp();
        $connection = $this->journalConnection();
        $deviations = $this->deviations($connection);
        fwrite(\STDERR, \sprintf("\n[measurement] %s: %d columns and %d indexes checked against the catalog, deviations: %s\n", self::platformName($connection), $this->checkedColumns, $this->checkedIndexes, [] === $deviations ? 'none' : implode('; ', $deviations)));
        self::assertSame([], $deviations);
        self::assertGreaterThan(40, $this->checkedColumns);
        self::assertGreaterThanOrEqual(13, $this->checkedIndexes);
    }

    public function testSecondSchemaDiffOfTheInsightTablesIsEmpty(): void
    {
        $this->bootApp();
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        foreach ([1, 2] as $round) {
            $sql = array_values(array_filter($tool->getUpdateSchemaSql($metadata), static fn (string $s): bool => 1 === preg_match('/\b('.implode('|', self::TABLES).')\b/', $s)));
            self::assertSame([], $sql, 'schema diff round '.$round);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenProperties(): iterable
    {
        yield 'shorter VARCHAR' => ['ALTER TABLE messenger_execution MODIFY message_id VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL', 'messenger_execution.message_id: length 64 expected, found 32'];
        yield 'UUID as VARBINARY' => ['ALTER TABLE messenger_execution MODIFY trace_id VARBINARY(16) NOT NULL', 'messenger_execution.trace_id: binary(16) expected, found varbinary(16)'];
        yield 'duration as INT' => ['ALTER TABLE messenger_execution MODIFY run_ms INT DEFAULT NULL', 'messenger_execution.run_ms: bigint expected, found int'];
        yield 'missing index' => ['DROP INDEX idx_mi_execution_trace ON messenger_execution', 'messenger_execution: index idx_mi_execution_trace missing'];
        yield 'index with a different column order' => ['DROP INDEX idx_mi_execution_outcome ON messenger_execution; CREATE INDEX idx_mi_execution_outcome ON messenger_execution (finished_at, outcome)', 'messenger_execution: index idx_mi_execution_outcome columns outcome,finished_at expected, found finished_at,outcome'];
        yield 'actor identifier case-insensitive' => ['ALTER TABLE messenger_audit MODIFY actor_identifier VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'messenger_audit.actor_identifier: collation utf8mb4_bin expected, found utf8mb4_unicode_ci'];
        yield 'unique constraint as plain index' => ['DROP INDEX uniq_mi_execution_execution_id ON messenger_execution; CREATE INDEX uniq_mi_execution_execution_id ON messenger_execution (execution_id)', 'messenger_execution: index uniq_mi_execution_execution_id must be unique'];
    }

    /**
     * Technical actor identifiers compare case-sensitively ("Admin" is not "admin") in both tables.
     */
    public function testActorIdentifiersCompareCaseSensitively(): void
    {
        $this->bootApp();
        $connection = $this->journalConnection();
        $at = new \DateTimeImmutable('2026-12-02 10:00:00.000', new \DateTimeZone('UTC'));
        foreach (['Admin', 'admin'] as $i => $actor) {
            $connection->insert('messenger_audit', ['action_id' => \Symfony\Component\Uid\Uuid::v7(), 'action' => 'retry', 'actor_identifier' => $actor, 'source' => 'cli', 'target_type' => 'execution', 'target_identifier' => null, 'trace_id' => null, 'status' => 'pending', 'created_at' => $at, 'finished_at' => null, 'details' => []], ['action_id' => 'uuid', 'created_at' => 'vivace_insight_datetime_ms', 'details' => 'json']);
            $connection->insert('messenger_schedule_pause', ['schedule_name' => 'default', 'task_id' => 'task'.$i, 'scope_key' => 'task:'.$i, 'paused_at' => $at, 'paused_by' => $actor, 'reason' => null, 'resume_at' => null, 'skipped_count' => 0, 'last_skipped_at' => null], ['paused_at' => 'vivace_insight_datetime_ms', 'skipped_count' => 'bigint']);
        }
        $count = static function (string $sql) use ($connection): int {
            $value = $connection->fetchOne($sql);

            return is_numeric($value) ? (int) $value : -1;
        };
        self::assertSame(1, $count("SELECT COUNT(*) FROM messenger_audit WHERE actor_identifier = 'admin'"));
        self::assertSame(1, $count("SELECT COUNT(*) FROM messenger_schedule_pause WHERE paused_by = 'admin'"));
        self::assertSame(2, $count('SELECT COUNT(DISTINCT actor_identifier) FROM messenger_audit'));
        foreach (['messenger_audit' => 'actor_identifier', 'messenger_schedule_pause' => 'paused_by'] as $table => $column) {
            $collation = $connection->fetchOne('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
            self::assertSame('utf8mb4_bin', $collation, "$table.$column");
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenProperties')]
    public function testDeliberatelyWrongPhysicalPropertiesAreDetected(string $alter, string $expected): void
    {
        $this->bootApp();
        $connection = $this->journalConnection();
        foreach (explode('; ', $alter) as $statement) {
            $connection->executeStatement($statement);
        }
        self::assertContains($expected, $this->deviations($connection));
    }

    private int $checkedColumns = 0;
    private int $checkedIndexes = 0;

    /**
     * @return list<string>
     */
    private function deviations(Connection $connection): array
    {
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $mariaDb = $connection->getDatabasePlatform() instanceof MariaDBPlatform;
        $deviations = [];
        $this->checkedColumns = $this->checkedIndexes = 0;
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            $table = $metadata->getTableName();
            if (!\in_array($table, self::TABLES, true)) {
                continue;
            }
            $catalog = [];
            foreach ($connection->fetchAllAssociative('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) as $row) {
                $row = array_change_key_case($row, \CASE_UPPER);
                $catalog[strtolower(self::str($row['COLUMN_NAME']))] = $row;
            }
            $checks = [];
            foreach ($connection->fetchAllAssociative('SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()') as $row) {
                $checks[] = strtolower(self::str(array_change_key_case($row, \CASE_UPPER)['CHECK_CLAUSE']));
            }
            foreach ($metadata->getFieldNames() as $field) {
                $mapping = $metadata->getFieldMapping($field);
                $column = $mapping->columnName;
                $row = $catalog[$column] ?? null;
                ++$this->checkedColumns;
                if (null === $row) {
                    $deviations[] = "$table.$column: column missing";
                    continue;
                }
                $type = strtolower(self::str($row['DATA_TYPE']));
                $columnType = strtolower(self::str($row['COLUMN_TYPE']));
                $expected = match ($mapping->type) {
                    'bigint' => 'bigint',
                    'integer' => 'int',
                    'boolean' => 'tinyint',
                    'string' => 'varchar',
                    'text' => 'longtext',
                    'json' => $mariaDb ? 'longtext' : 'json',
                    'uuid' => 'binary(16)',
                    'vivace_insight_datetime_ms', 'vivace_insight_datetime_s' => 'datetime',
                    default => 'unexpected mapping type '.$mapping->type,
                };
                $actual = 'uuid' === $mapping->type ? $columnType : $type;
                if ($expected !== $actual) {
                    $deviations[] = \sprintf('%s.%s: %s expected, found %s', $table, $column, $expected, $actual);
                }
                if ('string' === $mapping->type && (int) $mapping->length !== (int) self::str($row['CHARACTER_MAXIMUM_LENGTH'])) {
                    $deviations[] = \sprintf('%s.%s: length %d expected, found %s', $table, $column, (int) $mapping->length, self::str($row['CHARACTER_MAXIMUM_LENGTH']));
                }
                if ('json' === $mapping->type && $mariaDb && [] === array_filter($checks, static fn (string $c): bool => str_contains($c, 'json_valid(`'.$column.'`)'))) {
                    $deviations[] = "$table.$column: json_valid check expected (MariaDB JSON)";
                }
                if (('YES' === self::str($row['IS_NULLABLE'])) !== (bool) $mapping->nullable) {
                    $deviations[] = "$table.$column: nullability differs";
                }
            }
            $indexes = [];
            foreach ($connection->fetchAllAssociative('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]) as $row) {
                $row = array_change_key_case($row, \CASE_UPPER);
                $name = self::str($row['INDEX_NAME']);
                $indexes[$name]['columns'][] = strtolower(self::str($row['COLUMN_NAME']));
                $indexes[$name]['unique'] = '0' === self::str($row['NON_UNIQUE']);
            }
            $expectedIndexes = [];
            $table = (array) $metadata->table;
            foreach (['indexes' => false, 'uniqueConstraints' => true] as $kind => $unique) {
                foreach (\is_array($table[$kind] ?? null) ? $table[$kind] : [] as $name => $index) {
                    $expectedIndexes[(string) $name] = ['columns' => self::columns($index), 'unique' => $unique];
                }
            }
            $table = $metadata->getTableName();
            $expectedIndexes['PRIMARY'] = ['columns' => $metadata->getIdentifierColumnNames(), 'unique' => true];
            foreach ($expectedIndexes as $name => $index) {
                ++$this->checkedIndexes;
                $found = $indexes[$name] ?? null;
                if (null === $found) {
                    $deviations[] = "$table: index $name missing";
                    continue;
                }
                $columns = $index['columns'];
                if ($columns !== $found['columns']) {
                    $deviations[] = \sprintf('%s: index %s columns %s expected, found %s', $table, $name, implode(',', $columns), implode(',', $found['columns']));
                }
                if ($index['unique'] && !$found['unique']) {
                    $deviations[] = "$table: index $name must be unique";
                }
            }
        }

        // field collations through the product's physical schema inspector
        return [...$deviations, ...(new PhysicalSchemaInspector())->verify($connection, PhysicalSchemaInspector::expectedNullability($em))];
    }

    /**
     * Index columns of the mapping (array in ORM 3.8, value object in later versions).
     *
     * @return list<string>
     */
    private static function columns(mixed $index): array
    {
        $columns = \is_array($index) ? ($index['columns'] ?? []) : (\is_object($index) && property_exists($index, 'columns') ? $index->columns : []);

        return array_values(array_map(static fn (mixed $c): string => strtolower(self::str($c)), \is_array($columns) ? $columns : []));
    }

    private static function platformName(Connection $connection): string
    {
        return self::str($connection->fetchOne('SELECT VERSION()'));
    }

    private static function str(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
