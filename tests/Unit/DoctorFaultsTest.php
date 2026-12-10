<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Vivace\MessengerInsightBundle\Diagnostics\Doctor;
use Vivace\MessengerInsightBundle\Diagnostics\DoctorCheck;
use Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics;
use Vivace\MessengerInsightBundle\Inbox\InboxDiagnostics;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Transport\TransportRegistry;

/**
 * Doctor states that only faulty runtime services produce: missing services, cache pools that fail, keep nothing or
 * return something else, a failing lock store, serializer chains that are missing, fail or change the probe message,
 * and an unknown native structure of the type names. A failure names an exception class at most, never its text.
 *
 * Proves [test-plan/TM-93]
 */
final class DoctorFaultsTest extends TestCase
{
    private const string SECRET = 'secret-backend-host.internal:6379';

    public function testMissingRuntimeServicesFail(): void
    {
        $checks = self::checks(new Doctor(self::facts()));

        self::assertSame(['fail', 'fail', 'fail', 'fail', 'fail', 'fail', 'skip'], [
            $checks['journal.connection']['status'], $checks['tracking.integration']['status'], $checks['cache.reports']['status'],
            $checks['cache.snapshots']['status'], $checks['cache.workers']['status'], $checks['lock.store']['status'], $checks['transports.status']['status'],
        ]);
    }

    public function testAJournalOnTheBusinessConnectionAndAMissingBundleFail(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (['messenger_execution', 'messenger_schedule_pause', 'messenger_audit'] as $table) {
            $connection->executeStatement('CREATE TABLE '.$table.' (id INTEGER PRIMARY KEY)');
        }
        $facts = self::facts();
        $facts['bundles'] = [];
        $checks = self::checks(new Doctor($facts, journal: $connection, business: $connection));

        self::assertSame(['fail', 'pass', 'fail', 'pass', 'warn'], [
            $checks['platform.bundle']['status'], $checks['journal.connection']['status'], $checks['journal.separate']['status'],
            $checks['journal.tables']['status'], $checks['journal.mapping']['status'],
        ], 'journal writes would join business transactions; without an entity manager mapping and schema are not compared');
    }

    public function testFaultyCachePoolsFailWithoutTheirErrorText(): void
    {
        $checks = self::checks(new Doctor(self::facts(), reportPool: self::pool('throw'), snapshotPool: self::pool('lose'), workerPool: self::pool('other')));

        self::assertSame(['fail', \RuntimeException::class], [$checks['cache.reports']['status'], $checks['cache.reports']['details']['error_class'] ?? null], 'a pool that throws');
        self::assertSame(['fail', 'The cache pool did not keep a written item.'], [$checks['cache.snapshots']['status'], $checks['cache.snapshots']['message']], 'a pool that does not save');
        self::assertSame(['fail', 'The cache pool did not keep a written item.'], [$checks['cache.workers']['status'], $checks['cache.workers']['message']], 'a pool that returns something else');
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($checks));
    }

    public function testAFailingLockStoreFailsTheProbe(): void
    {
        $store = new class implements PersistingStoreInterface {
            public function save(Key $key): void
            {
                throw new \RuntimeException('secret-backend-host.internal:6379 refused');
            }

            public function delete(Key $key): void
            {
            }

            public function exists(Key $key): bool
            {
                return false;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
            }
        };
        $checks = self::checks(new Doctor(self::facts(), locks: new InsightLocks(new LockFactory($store), 'doctor-test')));

        self::assertSame('pass', $checks['lock.store']['status'], 'an unknown store class counts as shared and expiring');
        self::assertSame('fail', $checks['lock.probe']['status']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($checks));
    }

    public function testUnsuitableOrMissingLockStoresFailWithoutAProbe(): void
    {
        $memory = self::checks(new Doctor(self::facts(), locks: new InsightLocks(new LockFactory(new InMemoryStore()), 'doctor-test')));
        self::assertSame(['fail', 'InMemoryStore'], [$memory['lock.store']['status'], $memory['lock.store']['details']['store'] ?? null], 'a process-local store');
        self::assertArrayNotHasKey('lock.probe', $memory);

        $none = self::checks(new Doctor(self::facts(), locks: new InsightLocks(null, 'doctor-test')));
        self::assertSame('fail', $none['lock.store']['status'], 'no lock store configured');
        self::assertArrayNotHasKey('lock.probe', $none);
    }

    public function testSerializerChainsThatAreMissingFailingOrChangingTheProbeWarn(): void
    {
        $policies = ['missing' => ['stamp_mode' => 'native'], 'failing' => ['stamp_mode' => 'native'], 'changing' => ['stamp_mode' => 'native']];
        $integration = new IntegrationDiagnostics(null, new InboxDiagnostics(), $policies, array_fill_keys(array_keys($policies), Serializer::class));
        $serializers = new ServiceLocator([
            'failing' => static fn (): SerializerInterface => self::serializer(true),
            'changing' => static fn (): SerializerInterface => self::serializer(false),
        ]);
        $checks = self::checks(new Doctor(self::facts(), integration: $integration, transports: new TransportRegistry(new ServiceLocator([]), [], [], [], true), serializers: $serializers));

        self::assertSame(['warn', 'Known serializer, but its chain could not be located: no round trip was made.'], [$checks['serializer.missing']['status'], $checks['serializer.missing']['message']]);
        self::assertSame(['warn', \RuntimeException::class], [$checks['serializer.failing']['status'], $checks['serializer.failing']['details']['error_class'] ?? null]);
        self::assertSame(['warn', 'The decoded probe message differs from the encoded one.'], [$checks['serializer.changing']['status'], $checks['serializer.changing']['message']]);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($checks));
    }

    public function testTheTypeNameStatesWithoutAStatement(): void
    {
        $facts = self::facts();
        foreach ([['unavailable', [], 'warn'], ['not_applicable', [], 'skip'], ['checked', ['App\\Message\\Typed'], 'warn']] as [$status, $uncertain, $expected]) {
            $facts['type_names'] = ['status' => $status, 'checked' => [] === $uncertain ? 0 : 1, 'unregistered' => [], 'uncertain' => $uncertain];
            self::assertSame($expected, self::checks(new Doctor($facts))['serializer.type_names']['status'], $status);
        }
    }

    /**
     * @return array{enabled: bool, bundles: array<string, string>, backend: string, tracking: array{async: bool, sync: bool}, retention: array<string, int>, export: array<string, int>, scheduler: string, operation_timeouts: array<string, ?float>, journal_step: float, workers: bool, type_names: array{status: string, checked: int, unregistered: list<string>, uncertain: list<string>}}
     */
    private static function facts(): array
    {
        return ['enabled' => true, 'bundles' => ['VivaceMessengerInsightBundle' => 'x'], 'backend' => 'disabled', 'tracking' => ['async' => true, 'sync' => false], 'retention' => [], 'export' => [], 'scheduler' => 'disabled', 'operation_timeouts' => [], 'journal_step' => 7.0, 'workers' => true, 'type_names' => ['status' => 'checked', 'checked' => 0, 'unregistered' => [], 'uncertain' => []]];
    }

    /**
     * @return array<string, array{status: string, message: string, details: array<string, mixed>}>
     */
    private static function checks(Doctor $doctor): array
    {
        $checks = [];
        foreach ($doctor->run()->checks as $check) {
            \assert($check instanceof DoctorCheck);
            $checks[$check->id] = ['status' => $check->status->value, 'message' => $check->message, 'details' => $check->details];
        }

        return $checks;
    }

    /**
     * A pool that throws ("throw"), does not save ("lose") or returns another value ("other").
     */
    private static function pool(string $mode): CacheItemPoolInterface
    {
        return new class($mode) implements CacheItemPoolInterface {
            public function __construct(private readonly string $mode)
            {
            }

            public function getItem(string $key): CacheItemInterface
            {
                if ('throw' === $this->mode) {
                    throw new \RuntimeException('secret-backend-host.internal:6379 refused');
                }

                return new class($key, 'other' === $this->mode ? 'other' : null) implements CacheItemInterface {
                    public function __construct(private readonly string $key, private readonly mixed $value)
                    {
                    }

                    public function getKey(): string
                    {
                        return $this->key;
                    }

                    public function get(): mixed
                    {
                        return $this->value;
                    }

                    public function isHit(): bool
                    {
                        return null !== $this->value;
                    }

                    public function set(mixed $value): static
                    {
                        return $this; // never stores
                    }

                    public function expiresAt(?\DateTimeInterface $expiration): static
                    {
                        return $this;
                    }

                    public function expiresAfter(int|\DateInterval|null $time): static
                    {
                        return $this;
                    }
                };
            }

            /**
             * @return iterable<string, CacheItemInterface>
             */
            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(string $key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return 'lose' !== $this->mode;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }
        };
    }

    /**
     * A serializer that throws on encode, or decodes every message as another one.
     */
    private static function serializer(bool $throw): SerializerInterface
    {
        return new class($throw) implements SerializerInterface {
            public function __construct(private readonly bool $throw)
            {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return new Envelope(new \stdClass());
            }

            public function encode(Envelope $envelope): array
            {
                if ($this->throw) {
                    throw new \RuntimeException('secret-backend-host.internal:6379 refused');
                }

                return ['body' => '{}', 'headers' => []];
            }
        };
    }
}
