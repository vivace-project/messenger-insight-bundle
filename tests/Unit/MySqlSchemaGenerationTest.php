<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Doctrine\SchemaListener;
use Vivace\MessengerInsightBundle\Tests\Support\DbalTypes;

/**
 * Generated MySQL/MariaDB DDL of the Insight tables without a server (platform from serverVersion, no connection):
 * explicit collation, DATETIME(3), second-precise resume_at, BIGINT durations. The physical result on real servers is
 * verified by the server suite.
 *
 * Proves [test-plan/TM-10, TM-11, TM-16]
 */
final class MySqlSchemaGenerationTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function servers(): iterable
    {
        yield 'MySQL 8.4' => ['8.4.5'];
        yield 'MariaDB 10.11' => ['10.11.18-MariaDB'];
    }

    #[DataProvider('servers')]
    public function testGeneratedDdl(string $serverVersion): void
    {
        $config = ORMSetup::createConfiguration(true);
        $config->setMetadataDriverImpl(new SimplifiedXmlDriver([\dirname(__DIR__, 2).'/config/doctrine' => 'Vivace\\MessengerInsightBundle'], '.orm.xml'));
        $config->enableNativeLazyObjects(true);
        // the editor API needs ORM 3.8 and DBAL 4.5 (mixed constellations)
        if ((new \ReflectionClass($config))->hasMethod('setUseSchemaEditorApi') && (new \ReflectionClass(\Doctrine\DBAL\Schema\Schema::class))->hasMethod('edit')) {
            $config->setUseSchemaEditorApi(true);
        }
        $events = new EventManager();
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'serverVersion' => $serverVersion], DbalTypes::configuration());
        $em = new EntityManager($connection, $config, $events);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($em);
        $events->addEventListener([ToolEvents::postGenerateSchemaTable], new SchemaListener($registry, 'default'));

        $sql = implode(";\n", (new SchemaTool($em))->getCreateSchemaSql($em->getMetadataFactory()->getAllMetadata()));
        self::assertMatchesRegularExpression('/finished_at DATETIME\(3\) NOT NULL/', $sql);
        self::assertMatchesRegularExpression('/started_at DATETIME\(3\) DEFAULT NULL/', $sql);
        self::assertMatchesRegularExpression('/paused_at DATETIME\(3\) NOT NULL/', $sql, 'pause in milliseconds');
        self::assertMatchesRegularExpression('/created_at DATETIME\(3\) NOT NULL/', $sql, 'audit in milliseconds');
        self::assertMatchesRegularExpression('/resume_at DATETIME DEFAULT NULL/', $sql, 'resume_at second-precise');
        self::assertMatchesRegularExpression('/run_ms BIGINT DEFAULT NULL/', $sql, 'run_ms as BIGINT');
        self::assertMatchesRegularExpression('/message_id VARCHAR\(64\) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_bin`/', $sql, 'technical identity binary');
        self::assertMatchesRegularExpression('/label LONGTEXT CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_unicode_ci`/', $sql);
        self::assertMatchesRegularExpression('/tag_path LONGTEXT CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_bin`/', $sql, 'tags case-sensitive');
        self::assertMatchesRegularExpression('/actor_identifier VARCHAR\(255\) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_bin`/', $sql, 'technical actor identity binary');
        self::assertMatchesRegularExpression('/paused_by VARCHAR\(255\) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_bin`/', $sql, 'technical actor identity binary');
        self::assertMatchesRegularExpression('/reason LONGTEXT CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_unicode_ci`/', $sql, 'free text unchanged (no further collation change)');
        self::assertMatchesRegularExpression('/execution_id BINARY\(16\) NOT NULL/', $sql);
        self::assertStringContainsString('UNIQUE INDEX uniq_mi_execution_execution_id (execution_id)', $sql);
        self::assertStringContainsString('INDEX idx_mi_execution_finished (finished_at, id)', $sql);
        self::assertSame(1, substr_count($sql, 'CREATE TABLE messenger_execution'), 'exactly three tables');
        self::assertSame(3, substr_count($sql, 'CREATE TABLE'));
    }
}
