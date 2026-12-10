<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * messenger:insight:doctor: every mandatory area with a positive and a negative configuration, optional integrations
 * as SKIP, the kill switch, the exit codes (FAIL 1, --strict also WARN 1, invalid input 2), no business side effect
 * (no message, no handler, no journal execution, no audit entry, no schema change) and no credentials or exception
 * texts in the output.
 *
 * Proves [test-plan/TM-81, TM-85]
 */
#[Group('scheduler')]
final class DoctorCommandTest extends InsightTestCase
{
    public function testAWorkingInstallationCoversEveryAreaWithoutSideEffects(): void
    {
        $this->bootApp(['backend' => true, 'insight' => ['workers' => ['enabled' => true]]]);
        $before = $this->rows();

        [$exit, $report] = $this->doctor();

        self::assertSame(0, $exit, 'warnings only: '.(string) json_encode(array_values(array_filter($report['checks'], static fn (array $c): bool => 'fail' === $c['status']))));
        $statuses = array_column($report['checks'], 'status', 'id');
        foreach (['platform.php', 'platform.symfony', 'platform.packages', 'platform.extensions', 'platform.bundle', 'journal.connection', 'journal.separate', 'journal.tables', 'journal.mapping', 'journal.schema', 'journal.indexes', 'tracking.status', 'tracking.identity_stamps', 'cache.reports', 'cache.snapshots', 'cache.workers', 'lock.store', 'lock.probe', 'transports.guard', 'serializer.mixed_trust', 'scheduler.mi_mh', 'scheduler.pauses', 'scheduler.trigger', 'operations.kill_switch', 'operations.retention', 'operations.exports'] as $id) {
            self::assertArrayHasKey($id, $statuses, $id);
            self::assertNotSame('fail', $statuses[$id], $id);
        }
        self::assertSame('pass', $statuses['journal.indexes'], 'including idx_mi_execution_stats');
        self::assertSame('pass', $statuses['serializer.async'], 'encode and decode of the probe message with the chain of the transport');
        self::assertSame('warn', $statuses['scheduler.mi_dup'], 'ambiguous task ids');
        self::assertSame('pass', $statuses['platform.backend'], 'the admin, its theme and StimulusBundle registered');
        self::assertStringContainsString('symfony/messenger v8.2.1', implode(' ', $report['notes']), 'the native concurrency note names the installed version');
        self::assertSame($before, $this->rows(), 'no journal execution, no audit entry, no pause, no message in a transport');

        [$strict] = $this->doctor(['--strict' => true]);
        self::assertSame(1, $strict, '--strict: a warning fails');
        self::assertSame(2, $this->execute(['--format' => 'xml'])->getStatusCode());
        self::assertSame(2, $this->execute(['--unknown-option' => true])->getStatusCode(), 'a console parse error is invalid input');
    }

    public function testMissingTablesIndexesAndLockStoresFail(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $this->journalConnection()->createSchemaManager()->dropIndex('idx_mi_execution_stats', 'messenger_execution');
        [$exit, $report] = $this->doctor();
        self::assertSame(1, $exit);
        $checks = array_column($report['checks'], null, 'id');
        self::assertSame(['fail', ['messenger_execution.idx_mi_execution_stats']], [$checks['journal.indexes']['status'], $checks['journal.indexes']['details']['missing'] ?? null]);
        $this->journalConnection()->executeStatement('DROP TABLE messenger_audit');
        [, $report] = $this->doctor();
        $checks = array_column($report['checks'], null, 'id');
        self::assertSame(['fail', ['messenger_audit']], [$checks['journal.tables']['status'], $checks['journal.tables']['details']['missing'] ?? null], 'no automatic migration');
        self::assertFalse($this->journalConnection()->createSchemaManager()->tablesExist(['messenger_audit']), 'the doctor changes no schema');

        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'locking' => ['store' => 'missing']]]);
        [, $report] = $this->doctor();
        self::assertSame('fail', array_column($report['checks'], 'status', 'id')['lock.store']);
    }

    public function testAnEnabledBackendWithoutItsBundlesFails(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        [$exit, $report] = $this->doctor();
        self::assertSame([1, 'fail'], [$exit, array_column($report['checks'], 'status', 'id')['platform.backend']]);
    }

    public function testAProcessLocalReportPoolFails(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'tracking' => ['report_cache_pool' => 'cache.mi_test_array']], 'extensions' => ['framework' => ['cache' => ['pools' => ['cache.mi_test_array' => ['adapter' => 'cache.adapter.array']]]]]]);
        [$exit, $report] = $this->doctor();
        self::assertSame(1, $exit);
        $check = array_column($report['checks'], null, 'id')['cache.reports'];
        self::assertSame(['fail', 'ArrayAdapter'], [$check['status'], $check['details']['adapter'] ?? null]);
    }

    public function testOptionalIntegrationsAreSkipped(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'transports' => ['enabled' => false], 'scheduler' => ['enabled' => false], 'admin' => ['enabled' => false]]]);
        [$exit, $report] = $this->doctor();
        $statuses = array_column($report['checks'], 'status', 'id');
        self::assertSame(['skip', 'skip', 'skip', 'skip', 'skip'], [$statuses['transports.status'], $statuses['serializer.status'], $statuses['scheduler.status'], $statuses['cache.workers'], $statuses['platform.backend']]);
        self::assertSame([], array_values(array_filter(array_keys($statuses), static fn (string $id): bool => str_starts_with($id, 'serializer.') && !\in_array($id, ['serializer.status', 'serializer.type_names'], true))), 'no serializer chain warning without the transport integration');
        self::assertSame('skip', $statuses['serializer.type_names'], 'the native type name registration is checked independently; no message uses a serialized type name');
        self::assertSame(0, $exit, (string) json_encode(array_values(array_filter($report['checks'], static fn (array $c): bool => 'fail' === $c['status']))));
    }

    public function testTheKillSwitchIsReportedAndEverythingElseSkipped(): void
    {
        $this->bootApp(['insight' => ['enabled' => false], 'no_schema' => true]);
        [$exit, $report] = $this->doctor();
        $statuses = array_column($report['checks'], 'status', 'id');
        self::assertSame(['warn', 'skip', 'skip', 'skip'], [$statuses['operations.kill_switch'], $statuses['journal.status'], $statuses['scheduler.status'], $statuses['platform.backend']]);
        self::assertSame(0, $exit);
        self::assertSame(1, $this->doctor(['--strict' => true])[0]);
    }

    public function testNoCredentialOrExceptionTextIsPrinted(): void
    {
        // a journal that cannot be opened; its path stands in for a DSN with credentials
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['enabled' => false]], 'journal_url' => 'sqlite:////nonexistent-mi-doctor/mi_user-s3cr3t-Pa55/journal.db', 'no_schema' => true]);
        $tester = $this->execute(['-v' => true]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('FAIL journal.connection', $tester->getDisplay());
        foreach (['s3cr3t-Pa55', 'mi_user', 'nonexistent-mi-doctor', 'SQLSTATE', 'unable to open'] as $secret) {
            self::assertStringNotContainsString($secret, $tester->getDisplay(), $secret);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: int, 1: array{checks: list<array{id: string, status: string, details: array<string, mixed>}>, notes: list<string>}}
     */
    private function doctor(array $options = []): array
    {
        $tester = $this->execute(['--format' => 'json'] + $options);
        /** @var array{checks: list<array{id: string, status: string, details: array<string, mixed>}>, notes: list<string>} $report */
        $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($report) && \is_array($report['checks'] ?? null) && \is_array($report['notes'] ?? null));

        return [$tester->getStatusCode(), $report];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(array $input): CommandTester
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:insight:doctor'));
        $tester->execute($input, ['interactive' => false, 'verbosity' => true === ($input['-v'] ?? null) ? \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE : \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_NORMAL]);

        return $tester;
    }

    /**
     * @return array<string, int>
     */
    private function rows(): array
    {
        $rows = [];
        foreach (['messenger_execution', 'messenger_audit', 'messenger_schedule_pause', 'messenger_messages'] as $table) {
            $connection = 'messenger_messages' === $table ? $this->businessConnection() : $this->journalConnection();
            $value = $connection->fetchOne('SELECT COUNT(*) FROM '.$table);
            $rows[$table] = is_numeric($value) ? (int) $value : -1;
        }

        return $rows;
    }
}
