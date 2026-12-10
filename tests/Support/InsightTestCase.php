<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Kernel;

/**
 * Boots the test application with an isolated SQLite database per test (or MI_TEST_DATABASE_URL for server runs),
 * creates the Insight schema and gives access to the journal rows.
 */
abstract class InsightTestCase extends TestCase
{
    protected ?Kernel $kernel = null;
    /** @var array<string, mixed> */
    protected array $options = [];

    /** exception handler before the first kernel boot of this test (restored afterwards) */
    private mixed $exceptionHandler = false;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
        $this->restoreExceptionHandlers();
        parent::tearDown();
    }

    /**
     * The framework may register its error handler while booting; give the test runner its handler stack back.
     */
    private function restoreExceptionHandlers(): void
    {
        if (false === $this->exceptionHandler) {
            return;
        }
        for ($i = 0; $i < 10; ++$i) {
            $current = set_exception_handler(null);
            restore_exception_handler();
            if ($current === $this->exceptionHandler) {
                break;
            }
            restore_exception_handler();
        }
        $this->exceptionHandler = false;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function bootApp(array $options = []): Kernel
    {
        $this->kernel?->shutdown();
        $token = $options['token'] ?? str_replace('\\', '_', static::class).'_'.$this->name().'_'.bin2hex(random_bytes(3));
        $options['token'] = preg_replace('/[^A-Za-z0-9_]/', '_', \is_string($token) ? $token : 'default');
        $server = getenv('MI_TEST_DATABASE_URL');
        if (\is_string($server) && '' !== $server && !isset($options['database_url'])) {
            $options['database_url'] = $server;
        }
        $this->options = $options;
        $fs = new Filesystem();
        $state = Kernel::varDir().'/test/'.$options['token'];
        if (!isset($options['keep_state'])) {
            $fs->remove($state);
        }
        unset($options['keep_state']);
        $fs->mkdir($state);
        /** @var array{database_url?: string, journal_url?: string, insight?: array<string, mixed>, token?: string, messenger?: array<string, mixed>, extensions?: array<string, array<string, mixed>>, second_connection?: bool, connection_aliases?: array<string, string>, entity_manager_connections?: array<string, string>, monolog?: bool, profiler?: bool, inbox_fault?: bool, interop_decorator?: bool, dynamic_senders?: string, controllable_lock?: bool, backend?: bool, demo?: bool, stampede?: bool} $kernelOptions */
        $kernelOptions = $options;
        if (false === $this->exceptionHandler) {
            $this->exceptionHandler = set_exception_handler(null);
            restore_exception_handler();
        }
        $kernel = new Kernel('test', false, $kernelOptions);
        $kernel->boot();
        $this->kernel = $kernel;
        if (!isset($this->options['no_schema'])) {
            $this->createSchema();
        }

        return $kernel;
    }

    protected function container(): ContainerInterface
    {
        \assert(null !== $this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);

        return $container;
    }

    protected function service(string $id): object
    {
        $service = $this->container()->get($id);
        \assert(\is_object($service));

        return $service;
    }

    protected function bus(string $name = 'default'): MessageBusInterface
    {
        $bus = $this->service('mi_test.bus.'.$name);
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    /**
     * Kernel options of an independent journal connection with fault injection (AuditFaultConnection): on the server
     * database of a db-check run, otherwise a SQLite file. Never a SQLite journal next to a server schema.
     *
     * @return array{journal_url: string, extensions: array<string, array<string, mixed>>}
     */
    protected static function faultJournal(): array
    {
        $server = getenv('MI_TEST_DATABASE_URL');

        return [
            'journal_url' => \is_string($server) && '' !== $server ? $server : 'sqlite:///%mi_test.state_dir%/journal.db',
            'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['wrapper_class' => \Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection::class]]]]],
        ];
    }

    protected function businessConnection(): Connection
    {
        $connection = $this->service('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    protected function journalConnection(): Connection
    {
        $connection = $this->service('vivace_messenger_insight.journal.connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    public const string BUSINESS_ROW_DDL = 'CREATE TABLE business_row (id VARCHAR(64) NOT NULL)';

    /**
     * Drops every table of the test database (SQLite file of this test or the isolated mi_test_* server database, the
     * kernel refuses anything else). Server runs share one database for all tests: tests that need an empty database
     * (migration diff) call this explicitly.
     */
    protected function resetDatabase(): void
    {
        $connection = $this->businessConnection();
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            $connection->executeStatement('DROP TABLE '.$connection->quoteSingleIdentifier($table));
        }
    }

    /**
     * Compares decoded JSON values without key order: JSON object keys carry no semantic order (the native MySQL JSON
     * type reorders them), list order and values must be equal.
     */
    protected static function assertSameJson(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::assertSame(self::canonical($expected), self::canonical($actual), $message);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    protected function createSchema(): void
    {
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $connection = $em->getConnection();
        foreach (['messenger_execution', 'messenger_schedule_pause', 'messenger_audit', 'messenger_messages', 'messenger_inbox', 'business_row'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->createSchema($metadata);
        $connection->executeStatement(self::BUSINESS_ROW_DDL);
        $separateJournal = $this->container()->has('vivace_messenger_insight.journal.connection')
            && (isset($this->options['journal_url']) || !$this->journalConnection()->createSchemaManager()->tablesExist(['messenger_execution']));
        if ($separateJournal) {
            $journal = $this->journalConnection();
            foreach (['messenger_execution', 'messenger_schedule_pause', 'messenger_audit'] as $table) {
                $journal->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
            // only the three Insight tables: the journal may be the same (isolated) database as the business connection,
            // which already holds messenger_messages and business_row (server run 20261201T202507Z)
            foreach ($tool->getCreateSchemaSql($metadata) as $sql) {
                if (1 === preg_match('/^CREATE (TABLE|(UNIQUE )?INDEX \S+ ON) (messenger_execution|messenger_schedule_pause|messenger_audit)\b/i', $sql)) {
                    $journal->executeStatement($sql);
                }
            }
        }
    }

    /**
     * @return list<array<string, mixed>> journal rows with decoded UUIDs and JSON
     *
     * @phpstan-impure reads the current database state on every call
     */
    protected function executions(): array
    {
        $connection = $this->container()->has('vivace_messenger_insight.journal.connection') ? $this->journalConnection() : $this->businessConnection();
        $result = [];
        foreach ($connection->fetchAllAssociative('SELECT * FROM messenger_execution ORDER BY id') as $row) {
            foreach (['execution_id', 'trace_id', 'worker_id', 'schedule_run_id'] as $uuid) {
                if (\is_string($row[$uuid] ?? null)) {
                    $row[$uuid] = Uuid::fromBinary($row[$uuid])->toRfc4122();
                }
            }
            foreach (['tags', 'handlers', 'error_details', 'payload'] as $json) {
                if (\is_string($row[$json] ?? null)) {
                    $row[$json] = json_decode($row[$json], true, 512, \JSON_THROW_ON_ERROR);
                }
            }
            $result[] = $row;
        }

        return $result;
    }

    /**
     * A scalar database value as string ('' otherwise), e.g. the result of fetchOne().
     */
    protected static function scalarText(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<array-key, mixed> $row
     */
    protected static function s(array $row, string|int $key): ?string
    {
        $value = $row[$key] ?? null;

        return null === $value || \is_scalar($value) ? (null === $value ? null : (string) $value) : self::fail("$key is not scalar");
    }

    /**
     * @param array<array-key, mixed> $row
     */
    protected static function i(array $row, string|int $key): ?int
    {
        $value = $row[$key] ?? null;

        return null === $value ? null : (is_numeric($value) ? (int) $value : self::fail("$key is not numeric"));
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    protected static function a(array $row, string|int $key): array
    {
        $value = $row[$key] ?? null;

        return \is_array($value) ? $value : self::fail("$key is not an array");
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<?string>
     */
    protected static function col(array $rows, string $key): array
    {
        return array_map(static fn (array $row): ?string => self::s($row, $key), $rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<?int>
     */
    protected static function attempts(array $rows): array
    {
        return array_map(static fn (array $row): ?int => self::i($row, 'attempt'), $rows);
    }

    /**
     * Consumes in this process with the native messenger:consume command.
     *
     * @param list<string> $receivers
     */
    protected function consume(array $receivers = ['async'], int $limit = 1, int $timeLimit = 10): CommandTester
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:consume'));
        $tester->execute(['receivers' => $receivers, '--limit' => (string) $limit, '--time-limit' => (string) $timeLimit, '--sleep' => '0.05']);

        return $tester;
    }

    /**
     * Runs the test application console in a separate process (real native worker).
     *
     * @param list<string> $arguments
     */
    protected function console(array $arguments, int $timeout = 120): Process
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__).'/TestApplication/bin/console', ...$arguments], null, [
            'MI_TEST_KERNEL_OPTIONS' => json_encode(array_diff_key($this->options, ['no_schema' => true, 'keep_state' => true]), \JSON_THROW_ON_ERROR),
        ], null, $timeout);
        $process->run();

        return $process;
    }

    protected function countRows(string $sql): int
    {
        $value = $this->businessConnection()->fetchOne($sql);

        return is_numeric($value) ? (int) $value : self::fail('not a count');
    }

    protected function stateDir(): string
    {
        \assert(null !== $this->kernel);

        return $this->kernel->stateDir();
    }
}
