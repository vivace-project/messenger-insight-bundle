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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\UnregisteredTypedMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler\MultiHostSchedule;
use Vivace\MessengerInsightBundle\Tests\TestApplication\TypedMessage\RegisteredTypedMessage;

/**
 * Doctor acceptance next to the working installation of DoctorCommandTest: the warning, skip and failure states of the
 * areas with representative installation states. Identity stamps, inbox and outbox; the lock budgets of an expiring
 * store; database-backed pools and stores (not probed, no table created); an unusable transport, an application
 * serializer and mixed interop trust; serialized type names that are not registered for decoding, checked against the
 * native decoding; scheduler limits (failing provider, unmatched exclusions, disabled trigger, pause without a lock
 * store); a physical schema deviation without repair. No output contains a DSN or an exception text.
 *
 * Proves [test-plan/TM-81, TM-93]
 */
#[Group('scheduler')]
final class DoctorAcceptanceTest extends InsightTestCase
{
    protected function tearDown(): void
    {
        MultiHostSchedule::reset();
        parent::tearDown();
    }

    public function testIdentityStampsInboxAndOutboxAreRecognized(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $checks = $this->checks();
        self::assertSame(['warn', 'skip', 'skip'], [$checks['tracking.identity_stamps']['status'], $checks['tracking.inbox']['status'], $checks['tracking.outbox']['status']], 'without identity stamps, inbox and outbox');

        $this->bootApp([
            'messenger' => [
                'identity_stamps' => true,
                'transports' => [
                    'pol_inbox' => ['dsn' => 'doctrine://default?queue_name=pol_inbox&auto_setup=true', 'inbox' => ['enabled' => true]],
                    'pol_target' => ['dsn' => 'doctrine://default?queue_name=pol_target&auto_setup=true', 'outbox' => 'doctrine://default?queue_name=pol_outbox&auto_setup=true'],
                ],
                'routing' => [PolicyMessage::class => ['pol_inbox']],
            ],
            'insight' => ['workers' => ['enabled' => false]],
        ]);
        $checks = $this->checks();
        self::assertSame(['pass', 'pass', 'pass'], [$checks['tracking.identity_stamps']['status'], $checks['tracking.inbox']['status'], $checks['tracking.outbox']['status']]);
        self::assertContains('pol_inbox', self::strings($checks['tracking.inbox']['details']['transports'] ?? null));
        self::assertContains('pol_target -> pol_target.outbox', self::strings($checks['tracking.outbox']['details']['transports'] ?? null));
    }

    public function testTheLockBudgetsOfAnExpiringStore(): void
    {
        $insight = ['workers' => ['enabled' => false], 'locking' => ['store' => 'mi_test']];
        $base = ['controllable_lock' => true, 'insight' => $insight];
        $this->bootApp($base);
        $checks = $this->checks();
        self::assertSame(['pass', 30], [$checks['lock.store']['status'], $checks['lock.store']['details']['lease'] ?? null], 'an unknown store class counts as expiring (conservative)');
        self::assertSame('warn', $checks['lock.budgets']['status'], 'transports without a declared operation_timeout');
        self::assertContains('async', self::strings($checks['lock.budgets']['details']['transports'] ?? null));

        $timeouts = [];
        foreach (self::strings($checks['lock.budgets']['details']['transports'] ?? null) as $transport) {
            $timeouts[$transport] = ['operation_timeout' => 5];
        }
        $this->bootApp(['controllable_lock' => true, 'insight' => $insight + ['transports' => ['overrides' => $timeouts]]]);
        self::assertSame('pass', $this->checks()['lock.budgets']['status'], 'every transport declares a budget below the lease');

        $this->bootApp(['controllable_lock' => true, 'insight' => ['locking' => ['store' => 'mi_test', 'lease' => 3]] + $insight]);
        $budgets = $this->checks()['lock.budgets'];
        self::assertSame(['fail', 3, 7], [$budgets['status'], $budgets['details']['lease'] ?? null, $budgets['details']['journal_step'] ?? null], 'connect 2 s + read 5 s is not below a lease of 3 s');
    }

    public function testDatabaseBackedPoolsAndStoresAreNotProbedAndCreateNoTable(): void
    {
        $this->bootApp([
            'extensions' => ['framework' => [
                'cache' => ['pools' => ['cache.messenger_insight.snapshots' => ['adapter' => 'cache.adapter.doctrine_dbal', 'provider' => 'doctrine.dbal.default_connection']]],
                'lock' => ['resources' => ['mi_db' => 'sqlite:///%mi_test.state_dir%/locks.db']],
            ]],
            'insight' => ['workers' => ['enabled' => false], 'locking' => ['store' => 'mi_db']],
        ]);
        $cacheTable = $this->businessConnection()->createSchemaManager()->tablesExist(['cache_items']); // from the schema listener of the application
        $lockTables = self::sqliteTables($this->stateDir().'/locks.db');
        $checks = $this->checks();
        self::assertSame(['warn', 'DoctrineDbalAdapter'], [$checks['cache.snapshots']['status'], $checks['cache.snapshots']['details']['adapter'] ?? null]);
        self::assertSame(['warn', 'DoctrineDbalStore'], [$checks['lock.probe']['status'], $checks['lock.probe']['details']['store'] ?? null]);
        self::assertSame($cacheTable, $this->businessConnection()->createSchemaManager()->tablesExist(['cache_items']), 'no cache table created by the doctor');
        if ($cacheTable) {
            $probes = $this->businessConnection()->fetchOne("SELECT COUNT(*) FROM cache_items WHERE item_id LIKE '%mi_doctor_%'");
            self::assertSame(0, is_numeric($probes) ? (int) $probes : -1, 'no probe item written');
        }
        self::assertSame($lockTables, self::sqliteTables($this->stateDir().'/locks.db'), 'no lock table created by the doctor');
    }

    public function testUnusableTransportsApplicationSerializersAndMixedTrustAreReported(): void
    {
        $this->bootApp([
            'messenger' => ['transports' => [
                'broken' => 'doctrine://missing_connection_mi_secret?queue_name=broken',
                'opaque' => ['dsn' => 'doctrine://default?queue_name=opaque&auto_setup=true', 'serializer' => 'mi_test.serializer.opaque'],
                'pol_a' => ['dsn' => 'doctrine://default?queue_name=pol_a&auto_setup=true', 'serializer' => 'messenger.transport.interop_serializer'],
                'pol_b' => ['dsn' => 'doctrine://default?queue_name=pol_b&auto_setup=true', 'serializer' => 'messenger.transport.interop_serializer'],
            ]],
            'insight' => ['workers' => ['enabled' => false], 'transports' => ['overrides' => [
                'pol_a' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true]],
                'pol_b' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => false]],
            ]]],
            'no_schema' => true, // the transport schema listener cannot create a table for the broken transport
        ]);
        [$exit, $checks, $raw] = $this->doctor();
        self::assertSame(1, $exit);
        self::assertSame(['fail', ['error_class' => 'transport_unavailable']], [$checks['transports.broken']['status'], $checks['transports.broken']['details']]);
        self::assertSame(['warn', 'ForeignSerializers'], [$checks['serializer.opaque']['status'], $checks['serializer.opaque']['details']['serializer'] ?? null], 'no stamp policy guarantee for an unknown serializer, which is not executed');
        self::assertSame('pass', $checks['serializer.pol_a']['status'], 'probe round trip through the interop chain');
        self::assertSame('warn', $checks['serializer.mixed_trust']['status']);
        self::assertStringNotContainsString('missing_connection_mi_secret', $raw, 'no DSN in the output');
    }

    public function testSerializedTypeNamesMustBeRegisteredForDecoding(): void
    {
        $json = ['typed_json' => ['dsn' => 'doctrine://default?queue_name=typed_json&auto_setup=true', 'serializer' => 'messenger.transport.symfony_serializer']];
        $this->bootApp(['messenger' => ['transports' => $json, 'routing' => [RegisteredTypedMessage::class => ['typed_json']]], 'insight' => ['workers' => ['enabled' => false]]]);
        $check = $this->checks()['serializer.type_names'];
        self::assertSame(['pass', 1], [$check['status'], $check['details']['classes'] ?? null]);
        $encoded = $this->serializer()->encode(new Envelope(new RegisteredTypedMessage('r-1')));
        self::assertSame('mi_test.typed_registered', $encoded['headers']['type'] ?? null);
        self::assertInstanceOf(RegisteredTypedMessage::class, $this->serializer()->decode($encoded)->getMessage(), 'the doctor statement holds: decodable');

        $this->bootApp(['messenger' => ['transports' => $json, 'routing' => [RegisteredTypedMessage::class => ['typed_json'], UnregisteredTypedMessage::class => ['typed_json']]], 'insight' => ['workers' => ['enabled' => false]]]);
        [$exit, $checks] = $this->doctor();
        self::assertSame([1, 'fail', [UnregisteredTypedMessage::class]], [$exit, $checks['serializer.type_names']['status'], $checks['serializer.type_names']['details']['classes'] ?? null]);
        $encoded = $this->serializer()->encode(new Envelope(new UnregisteredTypedMessage('u-1')));
        self::assertSame('mi_test.typed_unregistered', $encoded['headers']['type'] ?? null, 'encoding reads the attribute at runtime');
        try {
            $message = $this->serializer()->decode($encoded)->getMessage();
        } catch (\Throwable) {
            $message = null;
        }
        self::assertNotInstanceOf(UnregisteredTypedMessage::class, $message, 'the doctor statement holds: not decodable through the Symfony serializer');

        // the PHP serializer of the transport "async" decodes by class name: no finding
        $this->bootApp(['messenger' => ['routing' => [UnregisteredTypedMessage::class => ['async']]], 'insight' => ['workers' => ['enabled' => false]]]);
        $check = $this->checks()['serializer.type_names'];
        self::assertSame(['pass', 1], [$check['status'], $check['details']['classes'] ?? null]);
        $php = new \Symfony\Component\Messenger\Transport\Serialization\PhpSerializer();
        self::assertInstanceOf(UnregisteredTypedMessage::class, $php->decode($php->encode(new Envelope(new UnregisteredTypedMessage('u-2'))))->getMessage(), 'the PHP serializer decodes it');
    }

    public function testSchedulerLimitsAreReported(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['trigger' => ['excluded_tasks' => ['mi_main:no_such_task', 'no_such_schedule']]]]]);
        $checks = $this->checks();
        self::assertSame(['warn', ['mi_main:no_such_task', 'no_such_schedule']], [$checks['scheduler.exclusions']['status'], $checks['scheduler.exclusions']['details']['entries'] ?? null]);

        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['trigger' => ['enabled' => false]]]]);
        $trigger = $this->checks()['scheduler.trigger'];
        self::assertSame(['skip', 'trigger_disabled'], [$trigger['status'], $trigger['details']['reason'] ?? null], 'a deliberately disabled trigger is no warning');

        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'locking' => ['store' => 'missing']]]);
        $checks = $this->checks();
        self::assertSame(['fail', 'warn', 'lock_store_unavailable', 'warn'], [$checks['lock.store']['status'], $checks['scheduler.pauses']['status'], $checks['scheduler.pauses']['details']['reason'] ?? null, $checks['scheduler.trigger']['status']]);

        MultiHostSchedule::$laterDefinition = 'failing'; // the provider fails from its second read on
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $this->doctor();
        [$exit, $checks, $raw] = $this->doctor();
        self::assertSame([1, 'fail', \RuntimeException::class], [$exit, $checks['scheduler.mi_mh']['status'], $checks['scheduler.mi_mh']['details']['error_class'] ?? null]);
        self::assertStringNotContainsString('The schedule provider is unavailable', $raw, 'no exception text');
    }

    public function testTheSchedulerRoutingOfScheduledRunsAndManualTriggersIsExplained(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]); // use_messenger_routing: false, fallback async
        $routing = $this->checks()['scheduler.routing'];
        self::assertSame(['pass', 'disabled', 'async', false], [$routing['status'], $routing['details']['use_messenger_routing'] ?? null, $routing['details']['fallback_transport'] ?? null, $routing['details']['transport_override'] ?? null]);
        foreach (['run in the scheduler worker (scheduler.use_messenger_routing: false)', 'never runs a task in the scheduler worker', 'transports named on the task', 'else to the fallback transport "async"', 'on another worker than its scheduled runs'] as $part) {
            self::assertStringContainsString($part, $routing['message']);
        }
        self::assertStringNotContainsString('transport chosen for the trigger', $routing['message']);

        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false], 'scheduler' => ['trigger' => ['default_transport' => null, 'allow_transport_override' => true, 'allowed_transports' => ['async']]]],
            'extensions' => ['scheduler' => ['use_messenger_routing' => true]],
        ]);
        $routing = $this->checks()['scheduler.routing'];
        self::assertSame(['pass', 'enabled', null, true], [$routing['status'], $routing['details']['use_messenger_routing'] ?? null, $routing['details']['fallback_transport'] ?? null, $routing['details']['transport_override'] ?? null]);
        foreach (['follow the Messenger routing of their class (scheduler.use_messenger_routing: true)', 'a class without a sender runs in the scheduler worker', 'to the transport chosen for the trigger, else', 'else it refuses the trigger.', 'only a class without a sender is processed by another worker'] as $part) {
            self::assertStringContainsString($part, $routing['message']);
        }
    }

    public function testAPhysicalSchemaDeviationFailsWithoutRepair(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $journal = $this->journalConnection();
        $journal->executeStatement('DROP TABLE messenger_schedule_pause');
        // the same deliberate deviation on every platform: a nullable paused_at
        $journal->executeStatement($journal->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
            ? 'CREATE TABLE messenger_schedule_pause (id BIGINT AUTO_INCREMENT PRIMARY KEY, schedule_name VARCHAR(128) NOT NULL, task_id VARCHAR(255), scope_key VARCHAR(400) NOT NULL, paused_at DATETIME(3) NULL, paused_by VARCHAR(255) NOT NULL, reason LONGTEXT, resume_at DATETIME, skipped_count BIGINT NOT NULL, last_skipped_at DATETIME(3))'
            : 'CREATE TABLE messenger_schedule_pause (id INTEGER PRIMARY KEY, schedule_name VARCHAR(128) NOT NULL, task_id VARCHAR(255), scope_key VARCHAR(400) NOT NULL, paused_at DATETIME, paused_by VARCHAR(255) NOT NULL, reason CLOB, resume_at DATETIME, skipped_count INTEGER NOT NULL, last_skipped_at DATETIME)');
        $nullable = static fn (): bool => !($journal->createSchemaManager()->listTableColumns('messenger_schedule_pause')['paused_at'] ?? null)?->getNotnull();
        self::assertTrue($nullable(), 'deviation in place');
        [$exit, $checks] = $this->doctor();
        self::assertSame([1, 'fail'], [$exit, $checks['journal.schema']['status']]);
        $deviations = self::strings($checks['journal.schema']['details']['deviations'] ?? null);
        self::assertNotSame([], array_filter($deviations, static fn (string $d): bool => str_starts_with($d, 'messenger_schedule_pause.paused_at: nullable expected NO')), implode('; ', $deviations));
        self::assertTrue($nullable(), 'nothing was changed');
    }

    /**
     * @return array<string, array{status: string, message: string, details: array<string, mixed>}>
     */
    private function checks(): array
    {
        return $this->doctor()[1];
    }

    /**
     * @return array{0: int, 1: array<string, array{status: string, message: string, details: array<string, mixed>}>, 2: string}
     */
    private function doctor(): array
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:insight:doctor'));
        $tester->execute(['--format' => 'json'], ['interactive' => false]);
        $raw = $tester->getDisplay();
        $report = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($report) && \is_array($report['checks'] ?? null));
        /** @var list<array{id: string, status: string, message: string, details: array<string, mixed>}> $list */
        $list = $report['checks'];

        return [$tester->getStatusCode(), array_column($list, null, 'id'), $raw];
    }

    private function serializer(): SerializerInterface
    {
        $serializer = $this->service('mi_test.symfony_serializer');
        \assert($serializer instanceof SerializerInterface);

        return $serializer;
    }

    /**
     * Tables of a SQLite file read without the application (null: no file).
     *
     * @return ?list<string>
     */
    private static function sqliteTables(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $tables = (new \PDO('sqlite:'.$file))->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        \assert(false !== $tables);

        return array_values(array_filter($tables->fetchAll(\PDO::FETCH_COLUMN), 'is_string'));
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
