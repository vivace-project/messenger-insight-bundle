<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Diagnostics;

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Vivace\Exporter\Writer\TypedWriterInterface;
use Vivace\MessengerInsightBundle\Doctrine\PhysicalSchemaInspector;
use Vivace\MessengerInsightBundle\Export\XlsxWriter;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockStoreInfo;
use Vivace\MessengerInsightBundle\Transport\Capability;
use Vivace\MessengerInsightBundle\Transport\TransportInfo;
use Vivace\MessengerInsightBundle\Transport\TransportRegistry;

/**
 * Installation diagnosis of messenger:insight:doctor: platform and bundles, journal, tracking, cache, locks and the
 * report channel, transports and administrative actions, serializers and interop, scheduler, operation.
 *
 * Only reading checks and bounded technical probes: a cache item and a lock under temporary unique keys (removed
 * again) and an encode/decode round trip of DoctorProbe with a known native serializer, in memory. It never dispatches,
 * sends, consumes or handles a message, never calls a message factory, writes no journal execution, changes no schema
 * and no configuration [tech-decisions/TD-083]. It is no security boundary: a warning never replaces the runtime rules.
 * Output carries no DSN, credential or exception text, only exception classes.
 *
 * @internal
 */
final class Doctor
{
    private const string MIN_PHP = '8.4.1';
    private const string MIN_SYMFONY = '8.2.1';
    private const array REQUIRED_PACKAGES = [
        'doctrine/orm' => \Doctrine\ORM\EntityManager::class,
        'doctrine/dbal' => Connection::class,
        'symfony/messenger' => \Symfony\Component\Messenger\MessageBus::class,
        'symfony/lock' => \Symfony\Component\Lock\LockFactory::class,
        'symfony/console' => \Symfony\Component\Console\Command\Command::class,
    ];
    /** The packages of the optional backend. */
    private const array BACKEND_PACKAGES = [
        'vivace-project/admin-bundle' => \Vivace\AdminBundle\VivaceAdminBundle::class,
        'vivace-project/admin-orm-bundle' => \Vivace\AdminORMBundle\VivaceAdminORMBundle::class,
        'vivace-project/adminlte-theme-bundle' => \Vivace\AdminlteThemeBundle\VivaceAdminlteThemeBundle::class,
        'vivace-project/block-bundle' => \Vivace\BlockBundle\VivaceBlockBundle::class,
        'vivace-project/exporter' => \Vivace\Exporter\Writer\JsonWriter::class,
    ];
    private const array BACKEND_BUNDLES = ['VivaceAdminBundle', 'VivaceBlockBundle', 'VivaceAdminORMBundle', 'VivaceAdminlteThemeBundle', 'StimulusBundle', 'TwigBundle', 'SecurityBundle'];
    private const array JOURNAL_TABLES = ['messenger_execution', 'messenger_schedule_pause', 'messenger_audit'];

    /**
     * @param array{enabled: bool, bundles: array<string, string>, backend: string, tracking: array{async: bool, sync: bool}, retention: array<string, int>, export: array<string, int>, scheduler: string, operation_timeouts: array<string, ?float>, journal_step: float, workers: bool, type_names: array{status: string, checked: int, unregistered: list<string>, uncertain: list<string>}} $facts
     * @param ?ContainerInterface                                                                                                                                                                                                                                                                                                                                                                $serializers  transport name => serializer of its native chain
     * @param array<string, bool>                                                                                                                                                                                                                                                                                                                                                                $guardedBuses bus => carries the complete sender guard
     */
    public function __construct(
        private readonly array $facts,
        private readonly ?Connection $journal = null,
        private readonly ?Connection $business = null,
        private readonly ?EntityManagerInterface $entityManager = null,
        private readonly ?IntegrationDiagnostics $integration = null,
        private readonly ?SchedulerDiagnostics $scheduler = null,
        private readonly ?InsightLocks $locks = null,
        private readonly ?CacheItemPoolInterface $reportPool = null,
        private readonly ?CacheItemPoolInterface $snapshotPool = null,
        private readonly ?CacheItemPoolInterface $workerPool = null,
        private readonly ?TransportRegistry $transports = null,
        private readonly ?ContainerInterface $serializers = null,
        private readonly array $guardedBuses = [],
    ) {
    }

    public function run(): DoctorReport
    {
        $checks = [...$this->platform(), ...$this->operation()];
        if ($this->facts['enabled']) {
            $checks = [...$checks, ...$this->journal(), ...$this->tracking(), ...$this->caches(), ...$this->locks(), ...$this->transports(), ...$this->serializers(), $this->typeNames(), ...$this->scheduler()];
        } else {
            foreach (['journal', 'tracking', 'cache', 'lock', 'transports', 'serializer', 'scheduler'] as $area) {
                $checks[] = DoctorCheck::of($area.'.status', CheckStatus::Skip, 'Insight is disabled (kill switch): no runtime service to check.');
            }
        }

        return new DoctorReport($checks, $this->notes());
    }

    /**
     * @return list<DoctorCheck>
     */
    private function platform(): array
    {
        $checks = [];
        $checks[] = version_compare(\PHP_VERSION, self::MIN_PHP, '>=')
            ? DoctorCheck::of('platform.php', CheckStatus::Pass, 'PHP '.\PHP_VERSION.'.')
            : DoctorCheck::of('platform.php', CheckStatus::Fail, 'PHP '.\PHP_VERSION.' is older than the required '.self::MIN_PHP.'.');
        $checks[] = version_compare(Kernel::VERSION, self::MIN_SYMFONY, '>=')
            ? DoctorCheck::of('platform.symfony', CheckStatus::Pass, 'Symfony '.Kernel::VERSION.'.')
            : DoctorCheck::of('platform.symfony', CheckStatus::Fail, 'Symfony '.Kernel::VERSION.' is older than the required '.self::MIN_SYMFONY.'.');
        $missing = array_keys(array_filter(self::REQUIRED_PACKAGES, static fn (string $class): bool => !class_exists($class)));
        $checks[] = [] === $missing
            ? DoctorCheck::of('platform.packages', CheckStatus::Pass, 'All required packages are installed.', ['versions' => self::versions(array_keys(self::REQUIRED_PACKAGES))])
            : DoctorCheck::of('platform.packages', CheckStatus::Fail, 'Required packages are missing.', ['missing' => $missing]);
        // zip and the XML readers are needed by the optional XLSX export only (operations.exports)
        $extensions = array_values(array_filter(['json', 'mbstring', 'ctype'], static fn (string $ext): bool => !\extension_loaded($ext)));
        $checks[] = [] === $extensions
            ? DoctorCheck::of('platform.extensions', CheckStatus::Pass, 'The required PHP extensions are loaded.')
            : DoctorCheck::of('platform.extensions', CheckStatus::Fail, 'Required PHP extensions are missing.', ['missing' => $extensions]);
        $optional = [];
        foreach ($this->transportClasses() as $class) {
            if (str_contains($class, '\\Amqp\\') && !\extension_loaded('amqp')) {
                $optional[] = 'amqp';
            }
            if (str_contains($class, '\\Redis\\') && !\extension_loaded('redis') && !class_exists(\Relay\Relay::class)) {
                $optional[] = 'redis';
            }
        }
        if (!\function_exists('pcntl_signal')) {
            $optional[] = 'pcntl (messenger:insight cannot end cleanly on Ctrl+C)';
        }
        $checks[] = [] === $optional
            ? DoctorCheck::of('platform.optional_extensions', CheckStatus::Pass, 'No optional PHP extension is missing for the configured transports.')
            : DoctorCheck::of('platform.optional_extensions', CheckStatus::Warn, 'Optional PHP extensions are missing.', ['missing' => array_values(array_unique($optional))]);
        $checks[] = isset($this->facts['bundles']['VivaceMessengerInsightBundle'])
            ? DoctorCheck::of('platform.bundle', CheckStatus::Pass, 'The bundle is registered.')
            : DoctorCheck::of('platform.bundle', CheckStatus::Fail, 'The bundle is not registered in the kernel.');
        $checks[] = match ($this->facts['backend']) {
            'active' => [] === ($absent = array_values(array_diff(self::BACKEND_BUNDLES, array_keys($this->facts['bundles']))))
                ? DoctorCheck::of('platform.backend', CheckStatus::Pass, 'The backend is active with the theme and StimulusBundle.', ['versions' => self::versions(array_keys(self::BACKEND_PACKAGES))])
                : DoctorCheck::of('platform.backend', CheckStatus::Fail, 'The backend is active, but bundles are missing (without StimulusBundle the layout of the admin fails).', ['missing' => $absent]),
            'disabled' => DoctorCheck::of('platform.backend', CheckStatus::Skip, 'The backend is disabled (admin.enabled: false).'),
            'killswitch' => DoctorCheck::of('platform.backend', CheckStatus::Skip, 'Not checked: Insight is disabled (kill switch).'),
            default => [] !== ($absent = array_keys(array_filter(self::BACKEND_PACKAGES, static fn (string $class): bool => !class_exists($class))))
                ? DoctorCheck::of('platform.backend', CheckStatus::Skip, 'The backend is not installed: it needs the Vivace admin and its theme.', ['missing' => $absent])
                : DoctorCheck::of('platform.backend', CheckStatus::Fail, 'The backend is enabled, but VivaceAdminBundle, TwigBundle or SecurityBundle is not registered.'),
        };

        return $checks;
    }

    /**
     * @return list<DoctorCheck>
     */
    private function journal(): array
    {
        if (null === $this->journal) {
            return [DoctorCheck::of('journal.connection', CheckStatus::Fail, 'The journal connection is not available.')];
        }
        $checks = [];
        try {
            $this->journal->fetchOne('SELECT 1');
            $checks[] = DoctorCheck::of('journal.connection', CheckStatus::Pass, 'The journal database is reachable.', ['platform' => self::shortClass($this->journal->getDatabasePlatform()::class)]);
        } catch (\Throwable $e) {
            return [DoctorCheck::of('journal.connection', CheckStatus::Fail, 'The journal database is not reachable.', ['error_class' => $e::class])];
        }
        $checks[] = null !== $this->business && $this->business === $this->journal
            ? DoctorCheck::of('journal.separate', CheckStatus::Fail, 'The journal uses the business connection: journal writes would join business transactions.')
            : DoctorCheck::of('journal.separate', CheckStatus::Pass, 'The journal uses its own connection.');
        try {
            $manager = $this->journal->createSchemaManager();
            $missing = array_values(array_filter(self::JOURNAL_TABLES, static fn (string $t): bool => !$manager->tablesExist([$t])));
            if ([] !== $missing) {
                $checks[] = DoctorCheck::of('journal.tables', CheckStatus::Fail, 'Journal tables are missing: generate and run the migration for the journal connection.', ['missing' => $missing]);

                return $checks;
            }
            $checks[] = DoctorCheck::of('journal.tables', CheckStatus::Pass, 'The three journal tables exist.');
            if (null === $this->entityManager) {
                $checks[] = DoctorCheck::of('journal.mapping', CheckStatus::Warn, 'The journal entity manager is not available: mapping and physical schema were not compared.');

                return $checks;
            }
            $expected = PhysicalSchemaInspector::expectedNullability($this->entityManager);
            $checks[] = array_keys($expected) === array_values(array_intersect(array_keys($expected), self::JOURNAL_TABLES)) && 3 === \count($expected)
                ? DoctorCheck::of('journal.mapping', CheckStatus::Pass, 'The mapping of the three tables is loaded.')
                : DoctorCheck::of('journal.mapping', CheckStatus::Fail, 'The Doctrine mapping of the journal is incomplete.', ['tables' => array_keys($expected)]);
            $deviations = (new PhysicalSchemaInspector())->verify($this->journal, $expected);
            $checks[] = [] === $deviations
                ? DoctorCheck::of('journal.schema', CheckStatus::Pass, 'Column types, millisecond precision, collations and nullability match the mapping.')
                : DoctorCheck::of('journal.schema', CheckStatus::Fail, 'The physical schema deviates from the mapping; nothing was changed.', ['deviations' => \array_slice($deviations, 0, 20)]);
            $checks[] = $this->indexes($manager);
        } catch (\Throwable $e) {
            $checks[] = DoctorCheck::of('journal.schema', CheckStatus::Fail, 'The journal schema could not be read.', ['error_class' => $e::class]);
        }

        return $checks;
    }

    /**
     * @param \Doctrine\DBAL\Schema\AbstractSchemaManager<\Doctrine\DBAL\Platforms\AbstractPlatform> $manager
     */
    private function indexes(\Doctrine\DBAL\Schema\AbstractSchemaManager $manager): DoctorCheck
    {
        if (null === $this->entityManager) {
            return DoctorCheck::of('journal.indexes', CheckStatus::Warn, 'The index set was not compared.');
        }
        $missing = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $table = $metadata->getTableName();
            if (!\in_array($table, self::JOURNAL_TABLES, true)) {
                continue;
            }
            $physical = array_map('strtolower', array_keys($manager->listTableIndexes($table)));
            foreach (array_keys($metadata->table['indexes'] ?? []) as $name) {
                if (!\in_array(strtolower((string) $name), $physical, true)) {
                    $missing[] = $table.'.'.$name;
                }
            }
            foreach (array_keys($metadata->table['uniqueConstraints'] ?? []) as $name) {
                if (!\in_array(strtolower((string) $name), $physical, true)) {
                    $missing[] = $table.'.'.$name;
                }
            }
        }

        return [] === $missing
            ? DoctorCheck::of('journal.indexes', CheckStatus::Pass, 'Every mapped index exists, including idx_mi_execution_stats.')
            : DoctorCheck::of('journal.indexes', CheckStatus::Fail, 'Mapped indexes are missing: generate and run a migration.', ['missing' => $missing]);
    }

    /**
     * @return list<DoctorCheck>
     */
    private function tracking(): array
    {
        $tracking = $this->facts['tracking'];
        $checks = [DoctorCheck::of('tracking.status', CheckStatus::Pass, \sprintf('Tracking is active: asynchronous %s, synchronous %s by default.', $tracking['async'] ? 'on' : 'off', $tracking['sync'] ? 'on' : 'off'))];
        $report = $this->integration?->report();
        if (null === $report) {
            return [...$checks, DoctorCheck::of('tracking.integration', CheckStatus::Fail, 'The integration diagnostics are not available.')];
        }
        $identity = \is_array($report['identity_stamps'] ?? null) ? $report['identity_stamps'] : [];
        $checks[] = 'available' === ($identity['flows'] ?? null)
            ? DoctorCheck::of('tracking.identity_stamps', CheckStatus::Pass, 'Native identity stamps are active: flows are available.')
            : DoctorCheck::of('tracking.identity_stamps', CheckStatus::Warn, 'Native identity stamps are not active: flows and the inbox duplicate detection are limited.');
        $inbox = \is_array($report['inbox'] ?? null) ? $report['inbox'] : [];
        $checks[] = match ($inbox['status'] ?? null) {
            'active' => DoctorCheck::of('tracking.inbox', CheckStatus::Pass, 'Inbox duplicates are recorded as skipped executions.', ['transports' => $inbox['transports'] ?? []]),
            'unsupported_structure' => DoctorCheck::of('tracking.inbox', CheckStatus::Warn, 'The native inbox has an unknown structure: duplicate skips are not detected.'),
            default => DoctorCheck::of('tracking.inbox', CheckStatus::Skip, 'No native inbox is configured.'),
        };
        $outbox = array_values(array_filter($this->transportInfos(), static fn (TransportInfo $t): bool => null !== $t->outbox));
        $checks[] = [] === $outbox
            ? DoctorCheck::of('tracking.outbox', CheckStatus::Skip, 'No native outbox is configured.')
            : DoctorCheck::of('tracking.outbox', CheckStatus::Pass, 'Outbox transports are recognized.', ['transports' => array_map(static fn (TransportInfo $t): string => $t->name.' -> '.$t->outbox, $outbox)]);

        return $checks;
    }

    /**
     * @return list<DoctorCheck>
     */
    private function caches(): array
    {
        $checks = [$this->pool('cache.reports', $this->reportPool, true)];
        $checks[] = $this->pool('cache.snapshots', $this->snapshotPool, false);
        $checks[] = $this->facts['workers'] ? $this->pool('cache.workers', $this->workerPool, false) : DoctorCheck::of('cache.workers', CheckStatus::Skip, 'Worker monitoring is disabled.');

        return $checks;
    }

    /**
     * A bounded write, read and delete under a temporary unique key. A local probe proves no reachability from other
     * hosts.
     */
    private function pool(string $id, ?CacheItemPoolInterface $pool, bool $reportChannel): DoctorCheck
    {
        if (null === $pool) {
            return DoctorCheck::of($id, CheckStatus::Fail, 'The cache pool is not available.');
        }
        $adapter = $pool::class;
        $inner = self::innerAdapter($pool);
        if (self::databaseBacked(($inner ?? $pool)::class)) {
            // a database-backed pool creates its table on the first write: no probe, no schema change
            return DoctorCheck::of($id, CheckStatus::Warn, 'A database-backed cache pool is not probed (it may create its table on the first write); check it once manually.', ['adapter' => self::shortClass(($inner ?? $pool)::class)]);
        }
        $key = 'mi_doctor_'.bin2hex(random_bytes(8));
        $saved = false;
        $read = null;
        try {
            $item = $pool->getItem($key);
            $item->set('probe');
            $item->expiresAfter(60); // never a lasting item, also if the deletion fails
            $saved = $pool->save($item);
            $read = $pool->getItem($key)->get();
        } catch (\Throwable $e) {
            return DoctorCheck::of($id, CheckStatus::Fail, 'The cache pool cannot be written or read.', ['adapter' => self::shortClass($adapter), 'error_class' => $e::class]);
        } finally {
            try {
                $pool->deleteItem($key);
            } catch (\Throwable) {
                // the item expires after 60 seconds
            }
        }
        if (!$saved || 'probe' !== $read) {
            return DoctorCheck::of($id, CheckStatus::Fail, 'The cache pool did not keep a written item.', ['adapter' => self::shortClass($adapter)]);
        }
        if ($inner instanceof ArrayAdapter) {
            return DoctorCheck::of($id, CheckStatus::Fail, 'The cache pool lives in the memory of one process: other processes do not see its items.', ['adapter' => self::shortClass($inner::class)]);
        }
        if ($reportChannel && ($inner instanceof FilesystemAdapter || $inner instanceof PhpFilesAdapter)) {
            return DoctorCheck::of($id, CheckStatus::Warn, 'The report pool is local to this host: it serves worker processes and their executors only on the same host.', ['adapter' => self::shortClass($inner::class)]);
        }

        return DoctorCheck::of($id, CheckStatus::Pass, 'The cache pool can be written and read on this host.', ['adapter' => self::shortClass(($inner ?? $pool)::class)]);
    }

    /**
     * @return list<DoctorCheck>
     */
    private function locks(): array
    {
        if (null === $this->locks) {
            return [DoctorCheck::of('lock.store', CheckStatus::Fail, 'The Insight lock service is not available.')];
        }
        $store = $this->locks->storeInfo();
        $checks = [match ($store->kind) {
            LockStoreInfo::NONE => DoctorCheck::of('lock.store', CheckStatus::Fail, 'No lock store is configured: administrative actions, pause, trigger and prune are disabled.'),
            LockStoreInfo::UNSUITABLE => DoctorCheck::of('lock.store', CheckStatus::Fail, 'The lock store does not lock across processes: administrative actions are disabled.', ['store' => $store->class]),
            LockStoreInfo::LOCAL => DoctorCheck::of('lock.store', CheckStatus::Warn, 'The lock store locks on this host only: suitable for single-host operation, not for several hosts.', ['store' => $store->class]),
            LockStoreInfo::SHARED_NON_EXPIRING => DoctorCheck::of('lock.store', CheckStatus::Pass, 'The lock store class is a shared, non-expiring store.', ['store' => $store->class]),
            default => DoctorCheck::of('lock.store', CheckStatus::Pass, 'The lock store class is a shared, expiring store.', ['store' => $store->class, 'lease' => $this->locks->lease()]),
        }];
        if ($store->usable() && self::databaseBacked((string) $store->class)) {
            $checks[] = DoctorCheck::of('lock.probe', CheckStatus::Warn, 'A database-backed lock store is not probed (it may create its table on the first lock).', ['store' => $store->class]);
        } elseif ($store->usable()) {
            try {
                $lock = $this->locks->acquire('doctor.'.bin2hex(random_bytes(8)), 1.0, 5.0);
                $ok = null !== $lock && $this->locks->confirm($lock);
                if (null !== $lock) {
                    $this->locks->release($lock);
                }
                $checks[] = $ok ? DoctorCheck::of('lock.probe', CheckStatus::Pass, 'A temporary lock was acquired, confirmed and released.') : DoctorCheck::of('lock.probe', CheckStatus::Fail, 'A temporary lock could not be acquired and confirmed.');
            } catch (\Throwable $e) {
                $checks[] = DoctorCheck::of('lock.probe', CheckStatus::Fail, 'The lock store failed.', ['error_class' => $e::class]);
            }
        }
        if ($store->expiring()) {
            $lease = $this->locks->lease();
            $undeclared = [];
            foreach ($this->transportInfos() as $transport) {
                if (\in_array($transport->category, [TransportInfo::CATEGORY_ASYNC, TransportInfo::CATEGORY_FAILURE], true) && null === ($this->facts['operation_timeouts'][$transport->name] ?? null)) {
                    $undeclared[] = $transport->name;
                }
            }
            $checks[] = match (true) {
                $this->facts['journal_step'] >= $lease => DoctorCheck::of('lock.budgets', CheckStatus::Fail, 'The journal step budget is not below the lock lease: retry, remove, pause, trigger and prune are disabled.', ['lease' => $lease, 'journal_step' => $this->facts['journal_step']]),
                [] !== $undeclared => DoctorCheck::of('lock.budgets', CheckStatus::Warn, 'Transports without a declared operation_timeout: retry and remove on them are disabled with an expiring lock store.', ['transports' => $undeclared, 'lease' => $lease]),
                default => DoctorCheck::of('lock.budgets', CheckStatus::Pass, 'Every transport declares an operation budget below the lock lease.', ['lease' => $lease]),
            };
        }

        return $checks;
    }

    /**
     * @return list<DoctorCheck>
     */
    private function transports(): array
    {
        if (null === $this->transports) {
            return [DoctorCheck::of('transports.status', CheckStatus::Skip, 'The transport integration is disabled (transports.enabled: false).')];
        }
        $checks = [];
        $guarded = $this->guardedBuses;
        $open = array_keys(array_filter($guarded, static fn (bool $secured): bool => !$secured));
        $checks[] = [] === $open
            ? DoctorCheck::of('transports.guard', CheckStatus::Pass, 'Every message bus carries the sender guard of the administrative actions.', ['buses' => array_keys($guarded)])
            : DoctorCheck::of('transports.guard', CheckStatus::Warn, 'Buses without the complete sender guard are not used for administrative actions.', ['buses' => $open]);
        foreach ($this->transportInfos() as $info) {
            if (!$info->available) {
                $checks[] = DoctorCheck::of('transports.'.$info->name, CheckStatus::Fail, 'The transport cannot be created.', ['error_class' => $info->error]);

                continue;
            }
            $reasons = [];
            foreach (['count' => $info->count, 'list' => $info->list, 'retry' => $info->retry, 'remove' => $info->remove] as $name => $capability) {
                if (\in_array($capability->state, [Capability::DISABLED, Capability::UNAVAILABLE], true)) {
                    $reasons[$name] = $capability->reason;
                }
            }
            $details = ['category' => $info->category, 'class' => self::shortClass($info->class ?? ''), 'failure_mapping' => $info->failureMapping] + ([] === $info->aliases ? [] : ['aliases' => $info->aliases]);
            $checks[] = [] === $reasons
                ? DoctorCheck::of('transports.'.$info->name, CheckStatus::Pass, 'Transport recognized; its capabilities are known.', $details)
                : DoctorCheck::of('transports.'.$info->name, CheckStatus::Warn, 'Some administrative capabilities are disabled for this transport.', $details + ['disabled' => $reasons]);
        }

        return $checks;
    }

    /**
     * @return list<DoctorCheck>
     */
    private function serializers(): array
    {
        $report = $this->integration?->report();
        if (null === $report) {
            return [];
        }
        if (null === $this->transports) {
            return [DoctorCheck::of('serializer.status', CheckStatus::Skip, 'The transport integration is disabled: the serializer chains are not inspected.')];
        }
        $checks = [];
        $policies = \is_array($report['transports'] ?? null) ? $report['transports'] : [];
        foreach ($policies as $name => $policy) {
            if (!\is_array($policy)) {
                continue;
            }
            $mode = \is_string($policy['stamp_mode'] ?? null) ? $policy['stamp_mode'] : 'native';
            $class = \is_string($policy['serializer'] ?? null) ? $policy['serializer'] : null;
            $details = ['stamp_mode' => $mode, 'serializer' => null === $class ? null : self::shortClass($class)];
            if (true !== ($policy['serializer_known'] ?? false)) {
                $checks[] = DoctorCheck::of('serializer.'.$name, CheckStatus::Warn, 'An application serializer of unknown behavior: Insight gives no stamp policy guarantee and does not execute it.', $details);

                continue;
            }
            $checks[] = $this->probe((string) $name, $details);
        }
        $checks[] = true === ($report['mixed_trust'] ?? false)
            ? DoctorCheck::of('serializer.mixed_trust', CheckStatus::Warn, 'Interop transports accept Insight headers differently: keep producers of different trust on separate transports.')
            : DoctorCheck::of('serializer.mixed_trust', CheckStatus::Pass, 'No mixed header acceptance between interop transports.');

        return $checks;
    }

    /**
     * Message classes with a serialized type name must be registered for the native decoding (compile-time result of
     * MessageTypeNamePass) [tech-decisions/TD-084].
     */
    private function typeNames(): DoctorCheck
    {
        $result = $this->facts['type_names'];
        if ('not_applicable' === $result['status']) {
            return DoctorCheck::of('serializer.type_names', CheckStatus::Skip, 'The Symfony serializer is not installed: serialized type names have no effect.');
        }
        if ('checked' !== $result['status']) {
            return DoctorCheck::of('serializer.type_names', CheckStatus::Warn, 'The registration of serialized type names could not be verified (unknown native structure).');
        }
        if ([] !== $result['unregistered']) {
            return DoctorCheck::of('serializer.type_names', CheckStatus::Fail, 'Message classes with a serialized type name are routed to a transport that decodes with the Symfony serializer, but are not registered for decoding: they can be sent, but not decoded. Let the container load them as resources (service loading with autoconfiguration).', ['classes' => $result['unregistered']]);
        }
        if ([] !== $result['uncertain']) {
            return DoctorCheck::of('serializer.type_names', CheckStatus::Warn, 'Message classes with a serialized type name are not registered for decoding: through the Symfony serializer (a transport with an unknown serializer, or a received message) they could not be decoded.', ['classes' => $result['uncertain']]);
        }

        return 0 === $result['checked']
            ? DoctorCheck::of('serializer.type_names', CheckStatus::Skip, 'No explicitly routed or handled message class uses a serialized type name.')
            : DoctorCheck::of('serializer.type_names', CheckStatus::Pass, 'Every explicitly routed or handled message class with a serialized type name is decodable: registered, or only on transports that decode by class name.', ['classes' => $result['checked']]);
    }

    /**
     * Encode and decode of DoctorProbe with the serializer chain of the transport, in memory; an encode success alone
     * proves nothing [tech-decisions/TD-084].
     *
     * @param array<string, mixed> $details
     */
    private function probe(string $transport, array $details): DoctorCheck
    {
        $serializer = null !== $this->serializers && $this->serializers->has($transport) ? $this->serializers->get($transport) : null;
        if (!$serializer instanceof SerializerInterface) {
            return DoctorCheck::of('serializer.'.$transport, CheckStatus::Warn, 'Known serializer, but its chain could not be located: no round trip was made.', $details);
        }
        try {
            $decoded = $serializer->decode($serializer->encode(new Envelope(new DoctorProbe())))->getMessage();
        } catch (\Throwable $e) {
            return DoctorCheck::of('serializer.'.$transport, CheckStatus::Warn, 'The probe message could not be encoded and decoded (e.g. signing or type registration limits it to application messages).', $details + ['error_class' => $e::class]);
        }

        return $decoded instanceof DoctorProbe && 'messenger-insight-doctor-probe' === $decoded->value
            ? DoctorCheck::of('serializer.'.$transport, CheckStatus::Pass, 'Encode and decode of a probe message succeed.', $details)
            : DoctorCheck::of('serializer.'.$transport, CheckStatus::Warn, 'The decoded probe message differs from the encoded one.', $details);
    }

    /**
     * @return list<DoctorCheck>
     */
    private function scheduler(): array
    {
        if (null === $this->scheduler) {
            return [DoctorCheck::of('scheduler.status', CheckStatus::Skip, match ($this->facts['scheduler']) {
                'disabled' => 'The scheduler integration is disabled (scheduler.enabled: false).',
                'not_installed' => 'symfony/scheduler is not installed.',
                default => 'The native scheduler is not active with Messenger.',
            })];
        }
        try {
            $report = $this->scheduler->report();
        } catch (\Throwable $e) {
            return [DoctorCheck::of('scheduler.status', CheckStatus::Fail, 'The scheduler could not be inspected.', ['error_class' => $e::class])];
        }
        $checks = [];
        $schedules = \is_array($report['schedules'] ?? null) ? $report['schedules'] : [];
        $cron = false;
        foreach ($schedules as $name => $schedule) {
            if (!\is_array($schedule)) {
                continue;
            }
            $id = 'scheduler.'.$name;
            if ('resolved' !== ($schedule['status'] ?? null)) {
                $checks[] = DoctorCheck::of($id, CheckStatus::Fail, 'The schedule provider failed: no statement about its tasks.', ['error_class' => $schedule['error_class'] ?? null]);

                continue;
            }
            $issues = array_filter([
                'no_receiver' => null === ($schedule['receiver'] ?? null) ? true : null,
                'ambiguous_tasks' => [] === ($schedule['ambiguous_tasks'] ?? []) ? null : $schedule['ambiguous_tasks'],
                'invalid_explicit_ids' => [] === ($schedule['invalid_explicit_ids'] ?? []) ? null : $schedule['invalid_explicit_ids'],
                'orphan_pauses' => [] === ($schedule['orphan_pauses'] ?? []) ? null : $schedule['orphan_pauses'],
            ]);
            foreach (\is_array($schedule['tasks'] ?? null) ? $schedule['tasks'] : [] as $task) {
                $cron = $cron || (\is_array($task) && \is_string($task['trigger'] ?? null) && 1 === preg_match('/^[\d*\/,\-]+( [\d*\/,\-A-Za-z?#LW]+){4}/', $task['trigger']));
            }
            $details = ['tasks' => \count(\is_array($schedule['tasks'] ?? null) ? $schedule['tasks'] : []), 'dynamic_tasks' => \count(\is_array($schedule['dynamic_tasks'] ?? null) ? $schedule['dynamic_tasks'] : [])];
            $checks[] = [] === $issues
                ? DoctorCheck::of($id, CheckStatus::Pass, 'Schedule resolved; receiver and task ids recognized.', $details)
                : DoctorCheck::of($id, CheckStatus::Warn, isset($issues['no_receiver'])
                    ? 'No schedule receiver recognized (e.g. a DSN resolved only at runtime): run ids and the pause skip are not active for it.'
                    : 'Schedule resolved with limits.', $details + $issues);
        }
        $pause = \is_array($report['pause'] ?? null) ? $report['pause'] : [];
        $store = \is_array($pause['store'] ?? null) ? $pause['store'] : [];
        $checks[] = true === ($store['readable'] ?? false)
            ? DoctorCheck::of('scheduler.pauses', 'supported' === ($pause['capability'] ?? null) ? CheckStatus::Pass : CheckStatus::Warn, 'supported' === ($pause['capability'] ?? null) ? 'The pause store is readable; pause and resume are available.' : 'The pause store is readable, but pause and resume are disabled.', ['reason' => $pause['reason'] ?? null])
            : DoctorCheck::of('scheduler.pauses', CheckStatus::Fail, 'The pause store cannot be read.', ['error_class' => $store['error_class'] ?? null]);
        $trigger = \is_array($report['trigger'] ?? null) ? $report['trigger'] : [];
        $checks[] = 'supported' === ($trigger['capability'] ?? null)
            ? DoctorCheck::of('scheduler.trigger', CheckStatus::Pass, 'Manual triggers are available.')
            : DoctorCheck::of('scheduler.trigger', 'disabled' === ($trigger['capability'] ?? null) && \in_array($trigger['reason'] ?? null, ['trigger_disabled', 'transport_runtime_disabled'], true) ? CheckStatus::Skip : CheckStatus::Warn, 'Manual triggers are not available.', ['reason' => $trigger['reason'] ?? null]);
        $checks[] = $this->schedulerRouting($trigger);
        if ($cron && !class_exists(\Cron\CronExpression::class)) {
            $checks[] = DoctorCheck::of('scheduler.cron', CheckStatus::Fail, 'Cron triggers need dragonmantank/cron-expression.');
        }
        $unmatched = \is_array($report['unmatched_exclusions'] ?? null) ? $report['unmatched_exclusions'] : [];
        if ([] !== $unmatched) {
            $checks[] = DoctorCheck::of('scheduler.exclusions', CheckStatus::Warn, 'Excluded tasks that match no task.', ['entries' => $unmatched]);
        }

        return $checks;
    }

    /**
     * Where scheduled runs and manual triggers process the messages of a task [tech-decisions/TD-065]: explained from
     * the native scheduler.use_messenger_routing and the trigger settings, without generating any task message.
     *
     * @param array<mixed> $trigger
     */
    private function schedulerRouting(array $trigger): DoctorCheck
    {
        $routing = \is_string($this->facts['scheduler_routing'] ?? null) ? $this->facts['scheduler_routing'] : 'unknown';
        $fallback = \is_string($trigger['default_transport'] ?? null) ? $trigger['default_transport'] : null;
        $override = true === ($trigger['allow_transport_override'] ?? false);
        $runs = match ($routing) {
            'enabled' => 'Scheduled messages follow the Messenger routing of their class (scheduler.use_messenger_routing: true); a class without a sender runs in the scheduler worker.',
            'disabled' => 'Scheduled messages run in the scheduler worker (scheduler.use_messenger_routing: false), except tasks that wrap their message in a RedispatchMessage.',
            'not_set' => 'scheduler.use_messenger_routing is not set: Symfony 8.2 runs scheduled messages in the scheduler worker and reports a deprecation; from Symfony 9.0 they follow the Messenger routing of their class.',
            default => 'Whether scheduled messages follow the Messenger routing could not be determined.',
        };
        $manual = 'A manual trigger never runs a task in the scheduler worker; it sends its messages '
            .($override ? 'to the transport chosen for the trigger, else ' : '')
            .'to the transports named on the task (RedispatchMessage or TransportNamesStamp), else along the Messenger routing of the class, else '
            .(null === $fallback ? 'it refuses the trigger.' : 'to the fallback transport "'.$fallback.'".');
        $limit = match ($routing) {
            'enabled' => ' So only a class without a sender is processed by another worker on a manual trigger than on its scheduled runs.',
            'unknown' => '',
            default => ' So a manual trigger can process a task on another worker than its scheduled runs.',
        };
        $details = ['use_messenger_routing' => $routing, 'fallback_transport' => $fallback, 'transport_override' => $override, 'task_transports' => 'not inspected (it would generate the task messages)'];

        return DoctorCheck::of('scheduler.routing', \in_array($routing, ['enabled', 'disabled'], true) ? CheckStatus::Pass : CheckStatus::Warn, $runs.' '.$manual.$limit, $details);
    }

    /**
     * @return list<DoctorCheck>
     */
    private function operation(): array
    {
        $checks = [$this->facts['enabled']
            ? DoctorCheck::of('operations.kill_switch', CheckStatus::Pass, 'Insight is enabled.')
            : DoctorCheck::of('operations.kill_switch', CheckStatus::Warn, 'Insight is disabled (enabled: false): no tracking and no journal; the privacy boundaries of the transports stay active.')];
        if ($this->facts['enabled']) {
            $checks[] = DoctorCheck::of('operations.retention', CheckStatus::Pass, 'The retention configuration is valid.', $this->facts['retention']);
            $checks[] = !interface_exists(TypedWriterInterface::class)
                ? DoctorCheck::of('operations.exports', CheckStatus::Pass, 'Export row limits are configured; the exports need vivace-project/exporter, which the backend installs.', $this->facts['export'] + ['xlsx' => 'not_installed'])
                : (XlsxWriter::available()
                ? DoctorCheck::of('operations.exports', CheckStatus::Pass, 'Export row limits are configured.', $this->facts['export'] + ['xlsx' => 'available'])
                : DoctorCheck::of('operations.exports', CheckStatus::Pass, 'Export row limits are configured; XLSX is not offered: it needs the optional package openspout/openspout and ext-zip (CSV and JSON only).', $this->facts['export'] + ['xlsx' => 'not_installed']));
        }

        return $checks;
    }

    /**
     * Limits that hold for every installation; they are no check result.
     *
     * @return list<string>
     */
    private function notes(): array
    {
        $messenger = self::versions(['symfony/messenger'])['symfony/messenger'] ?? 'unknown';

        return [
            \sprintf('Native process concurrency (symfony/messenger %s): verified with symfony/messenger 8.2.1, the first version that reports errors with a code that is not an integer (such as the PDOException of a DBAL exception) from executor processes correctly; older versions are not supported.', $messenger),
            'Worker liveness comes from heartbeats: a process that dies between two heartbeats is reported as stale only after the configured thresholds; a stale worker is no proof of a dead process.',
            'Multi-host operation (shared cache and lock store) cannot be proven from one host; the probes above are local.',
            'The daily external cron job of messenger:insight:prune cannot be verified by the doctor.',
            'Tracking overhead and statistics response times have documented measurement results and limits (see the documentation of limitations).',
            'messenger:failed:retry and other native commands keep their native semantics and create no Insight audit entry.',
        ];
    }

    /**
     * @return list<TransportInfo>
     */
    private function transportInfos(): array
    {
        try {
            return null === $this->transports ? [] : array_values($this->transports->all());
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function transportClasses(): array
    {
        return array_values(array_filter(array_map(static fn (TransportInfo $t): ?string => $t->class, $this->transportInfos())));
    }

    /**
     * @param list<string> $packages
     *
     * @return array<string, string>
     */
    private static function versions(array $packages): array
    {
        $versions = [];
        foreach ($packages as $package) {
            try {
                $versions[$package] = InstalledVersions::isInstalled($package) ? (InstalledVersions::getPrettyVersion($package) ?? 'unknown') : 'not installed';
            } catch (\Throwable) {
                $versions[$package] = 'unknown';
            }
        }

        return $versions;
    }

    private static function innerAdapter(CacheItemPoolInterface $pool): ?CacheItemPoolInterface
    {
        // a traceable or tag-aware wrapper (debug, profiler) hides the storage; reading its pool is diagnosis only
        foreach (['pool', 'itemsPool'] as $property) {
            if (property_exists($pool, $property)) {
                $reflection = new \ReflectionProperty($pool, $property);
                $inner = $reflection->getValue($pool);
                if ($inner instanceof CacheItemPoolInterface) {
                    return self::innerAdapter($inner);
                }
            }
        }

        return $pool;
    }

    /**
     * Cache adapters and lock stores on a database create their table on the first write.
     */
    private static function databaseBacked(string $class): bool
    {
        return 1 === preg_match('/(DoctrineDbal|Pdo|PostgreSql)(Adapter|Store)$/', $class);
    }

    private static function shortClass(string $class): string
    {
        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }
}
