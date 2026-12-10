<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Vivace\MessengerInsightBundle\Doctrine\PhysicalSchemaInspector;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * Data model and physical schema. On SQLite only types and nullability are physical; collation and DATETIME(3) are
 * proven
 * on MySQL/MariaDB by the server suite.
 *
 * Proves [test-plan/TM-10, TM-11, TM-16, TM-101]
 */
final class SchemaTest extends InsightTestCase
{
    public function testPhysicalSchemaMatchesTheSpecification(): void
    {
        $this->bootApp();
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $expected = PhysicalSchemaInspector::expectedNullability($em);
        self::assertCount(3, $expected, 'exactly three Insight tables');
        self::assertSame([], (new PhysicalSchemaInspector())->verify($this->journalConnection(), $expected));
        // catalog of the platform of the run (SQLite or the isolated server database), independent of DBAL versions
        $journal = $this->journalConnection();
        $sql = $journal->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
            ? "SELECT DISTINCT INDEX_NAME AS name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messenger_execution' AND INDEX_NAME <> 'PRIMARY'"
            : "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'messenger_execution' AND name NOT LIKE 'sqlite_autoindex%'";
        $indexes = array_map(static fn (array $r): string => strtolower((string) self::s($r, 'name')), $journal->fetchAllAssociative($sql));
        sort($indexes);
        self::assertSame(['idx_mi_execution_class', 'idx_mi_execution_correlation', 'idx_mi_execution_finished', 'idx_mi_execution_keep', 'idx_mi_execution_message', 'idx_mi_execution_outcome', 'idx_mi_execution_run', 'idx_mi_execution_stats', 'idx_mi_execution_trace', 'idx_mi_execution_transport', 'uniq_mi_execution_execution_id'], $indexes, 'concept indexes and the proposed covering statistics index only');
    }

    public function testPhysicalDeviationIsDetected(): void
    {
        $this->bootApp();
        $connection = $this->journalConnection();
        $connection->executeStatement('DROP TABLE messenger_schedule_pause');
        // the same deliberate deviations on both platforms: nullable paused_at, INTEGER instead of BIGINT
        $connection->executeStatement($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
            ? 'CREATE TABLE messenger_schedule_pause (id BIGINT AUTO_INCREMENT PRIMARY KEY, schedule_name VARCHAR(128) NOT NULL, task_id VARCHAR(255), scope_key VARCHAR(400) NOT NULL, paused_at DATETIME(3) NULL, paused_by VARCHAR(255) NOT NULL, reason LONGTEXT, resume_at DATETIME, skipped_count INT NOT NULL, last_skipped_at DATETIME(3))'
            : 'CREATE TABLE messenger_schedule_pause (id INTEGER PRIMARY KEY, schedule_name VARCHAR(128) NOT NULL, task_id VARCHAR(255), scope_key VARCHAR(400) NOT NULL, paused_at DATETIME, paused_by VARCHAR(255) NOT NULL, reason CLOB, resume_at DATETIME, skipped_count INTEGER NOT NULL, last_skipped_at DATETIME)');
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $deviations = (new PhysicalSchemaInspector())->verify($connection, PhysicalSchemaInspector::expectedNullability($em));
        $found = static fn (string $prefix): bool => [] !== array_filter($deviations, static fn (string $d): bool => str_starts_with($d, $prefix));
        self::assertTrue($found('messenger_schedule_pause.paused_at: nullable expected NO'), 'negative control: '.implode('; ', $deviations));
        self::assertTrue($found('messenger_schedule_pause.skipped_count: BIGINT expected, found '), implode('; ', $deviations));
    }

    public function testMigrationDiffIsStableAndKillSwitchKeepsTheTables(): void
    {
        foreach ([true, false] as $enabled) {
            $this->bootApp(['insight' => ['enabled' => $enabled], 'no_schema' => true]);
            $this->resetDatabase(); // empty database also in server runs (one shared isolated database)
            @mkdir($this->stateDir().'/migrations', 0777, true);
            $diff = $this->console(['doctrine:migrations:diff', '--no-interaction']);
            self::assertSame(0, $diff->getExitCode(), $diff->getErrorOutput().$diff->getOutput());
            $files = glob($this->stateDir().'/migrations/*.php') ?: [];
            self::assertCount(1, $files);
            $sql = (string) file_get_contents($files[0]);
            foreach (['messenger_execution', 'messenger_schedule_pause', 'messenger_audit'] as $table) {
                self::assertStringContainsString('CREATE TABLE '.$table, $sql, 'mapping kept with enabled='.var_export($enabled, true));
            }
            $migrate = $this->console(['doctrine:migrations:migrate', '--no-interaction']);
            self::assertSame(0, $migrate->getExitCode(), $migrate->getErrorOutput());
            $second = $this->console(['doctrine:migrations:diff', '--no-interaction']);
            self::assertStringContainsString('No changes detected', $second->getOutput().$second->getErrorOutput(), 'repeated diff is empty');
        }
    }
}
