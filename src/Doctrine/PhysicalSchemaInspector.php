<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Physical schema check of the three Insight tables [tech-decisions/TD-021]: the Doctrine comparator ignores column
 * definitions, so
 * precision, nullability, collation and BIGINT duration columns are verified independently of the migration diff
 * (used by tests now and by the doctor later). Returns human-readable deviations; an empty list means compliant.
 *
 * @internal
 */
final class PhysicalSchemaInspector
{
    /**
     * @return array<string, array<string, bool>> table => column => nullable, from the ORM mapping
     */
    public static function expectedNullability(EntityManagerInterface $em): array
    {
        $expected = [];
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            $table = $metadata->getTableName();
            if (!isset(SchemaSpecification::COLLATIONS[$table])) {
                continue;
            }
            foreach ($metadata->getFieldNames() as $field) {
                $mapping = $metadata->getFieldMapping($field);
                $expected[$table][$mapping->columnName] = (bool) ($mapping->nullable ?? false);
            }
        }

        return $expected;
    }

    /**
     * @param array<string, array<string, bool>> $nullability
     *
     * @return list<string>
     */
    public function verify(Connection $connection, array $nullability): array
    {
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            return $this->verifyMySql($connection, $nullability);
        }
        if ($platform instanceof SQLitePlatform) {
            return $this->verifySqlite($connection, $nullability);
        }

        return [\sprintf('unsupported platform %s', $platform::class)];
    }

    /**
     * @param array<string, array<string, bool>> $nullability
     *
     * @return list<string>
     */
    private function verifyMySql(Connection $connection, array $nullability): array
    {
        $deviations = [];
        foreach ($nullability as $table => $columns) {
            $rows = $connection->fetchAllAssociative(
                'SELECT COLUMN_NAME, DATA_TYPE, DATETIME_PRECISION, IS_NULLABLE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table],
            );
            $actual = [];
            foreach ($rows as $row) {
                $row = array_change_key_case($row, \CASE_UPPER);
                $actual[strtolower(self::str($row['COLUMN_NAME']))] = $row;
            }
            if ([] === $actual) {
                $deviations[] = "$table: table missing";
                continue;
            }
            foreach ($columns as $column => $nullable) {
                $row = $actual[$column] ?? null;
                if (null === $row) {
                    $deviations[] = "$table.$column: column missing";
                    continue;
                }
                if (('YES' === self::str($row['IS_NULLABLE'])) !== $nullable) {
                    $deviations[] = \sprintf('%s.%s: nullable expected %s, found %s', $table, $column, $nullable ? 'YES' : 'NO', self::str($row['IS_NULLABLE']));
                }
                $type = strtolower(self::str($row['DATA_TYPE']));
                if (\in_array($column, SchemaSpecification::MILLISECONDS[$table] ?? [], true) && ('datetime' !== $type || 3 !== self::int($row['DATETIME_PRECISION']))) {
                    $deviations[] = \sprintf('%s.%s: DATETIME(3) expected, found %s(%s)', $table, $column, $type, self::str($row['DATETIME_PRECISION']));
                }
                if (\in_array($column, SchemaSpecification::SECONDS[$table] ?? [], true) && ('datetime' !== $type || 0 !== self::int($row['DATETIME_PRECISION']))) {
                    $deviations[] = \sprintf('%s.%s: DATETIME(0) expected, found %s(%s)', $table, $column, $type, self::str($row['DATETIME_PRECISION']));
                }
                if (\in_array($column, SchemaSpecification::BIGINTS[$table] ?? [], true) && 'bigint' !== $type) {
                    $deviations[] = \sprintf('%s.%s: BIGINT expected, found %s', $table, $column, $type);
                }
                $collation = SchemaSpecification::COLLATIONS[$table][$column] ?? null;
                if (null !== $collation && $collation !== self::str($row['COLLATION_NAME'])) {
                    $deviations[] = \sprintf('%s.%s: collation %s expected, found %s', $table, $column, $collation, self::str($row['COLLATION_NAME']));
                }
            }
        }

        return $deviations;
    }

    /**
     * SQLite test platform: types and nullability only (no collation, no fractional precision in the type).
     *
     * @param array<string, array<string, bool>> $nullability
     *
     * @return list<string>
     */
    private function verifySqlite(Connection $connection, array $nullability): array
    {
        $deviations = [];
        foreach ($nullability as $table => $columns) {
            $actual = [];
            foreach ($connection->fetchAllAssociative(\sprintf('PRAGMA table_info(%s)', $connection->quoteSingleIdentifier($table))) as $row) {
                $actual[strtolower(self::str($row['name']))] = $row;
            }
            if ([] === $actual) {
                $deviations[] = "$table: table missing";
                continue;
            }
            foreach ($columns as $column => $nullable) {
                $row = $actual[$column] ?? null;
                if (null === $row) {
                    $deviations[] = "$table.$column: column missing";
                    continue;
                }
                $notNull = 1 === self::int($row['notnull']) || 1 === self::int($row['pk'] ?? 0);
                if ($notNull === $nullable) {
                    $deviations[] = \sprintf('%s.%s: nullable expected %s', $table, $column, $nullable ? 'YES' : 'NO');
                }
                $type = strtoupper(self::str($row['type']));
                $expectsDate = \in_array($column, [...(SchemaSpecification::MILLISECONDS[$table] ?? []), ...(SchemaSpecification::SECONDS[$table] ?? [])], true);
                if ($expectsDate && !str_starts_with($type, 'DATETIME')) {
                    $deviations[] = \sprintf('%s.%s: DATETIME expected, found %s', $table, $column, $type);
                }
                if (\in_array($column, SchemaSpecification::BIGINTS[$table] ?? [], true) && 'BIGINT' !== $type) {
                    $deviations[] = \sprintf('%s.%s: BIGINT expected, found %s', $table, $column, $type);
                }
            }
        }

        return $deviations;
    }

    private static function str(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
