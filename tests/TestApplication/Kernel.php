<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Vivace\MessengerInsightBundle\VivaceMessengerInsightBundle;

/**
 * Test and reference application of the product tests. Options (also from the environment variable
 * MI_TEST_KERNEL_OPTIONS as JSON, so that worker and executor processes boot the same application):
 *  - database_url: business connection (default: SQLite file in var/test/<token>/app.db);
 *  - journal_url: optional explicit journal connection "insight_journal" (otherwise journal.connection auto);
 *  - insight: configuration of vivace_messenger_insight (merged over the defaults of config/insight.php);
 *  - token: isolates database, state and cache of one test;
 *  - backend: the Vivace admin with the theme, security (one user per role set) and the bundle routes under /admin.
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** @var array{database_url?: string, journal_url?: string, insight?: array<string, mixed>, token?: string, messenger?: array<string, mixed>, extensions?: array<string, array<string, mixed>>, without_insight?: bool, second_connection?: bool, connection_aliases?: array<string, string>, entity_manager_connections?: array<string, string>, monolog?: bool, profiler?: bool, inbox_fault?: bool, interop_decorator?: bool, dynamic_senders?: string, controllable_lock?: bool, naive_pause_listener?: bool, relay_transport?: string, backend?: bool, without_xlsx?: bool} */
    private array $options;

    /**
     * @param array{database_url?: string, journal_url?: string, insight?: array<string, mixed>, token?: string, messenger?: array<string, mixed>, extensions?: array<string, array<string, mixed>>, without_insight?: bool, second_connection?: bool, connection_aliases?: array<string, string>, entity_manager_connections?: array<string, string>, monolog?: bool, profiler?: bool, inbox_fault?: bool, interop_decorator?: bool, dynamic_senders?: string, controllable_lock?: bool, naive_pause_listener?: bool, relay_transport?: string, backend?: bool, without_xlsx?: bool} $options
     */
    public function __construct(string $environment = 'test', bool $debug = false, array $options = [])
    {
        parent::__construct($environment, $debug);
        foreach (['database_url', 'journal_url'] as $key) {
            if (isset($options[$key])) {
                self::assertIsolatedTestDatabase($options[$key]);
            }
        }
        $this->options = $options;
    }

    /**
     * Every process of the test application (phpunit, separate workers, executor processes, schema commands) boots
     * this kernel: a server database is only accepted when it is exactly the throwaway database named in
     * MI_DB_CHECK_OWNED_DATABASE (see CONTRIBUTING.md); a mi_test_ prefix alone is not enough. Exception: the reserved name mi_test_unreachable for tests against a local fake socket without server.
     * SQLite files are local test files. The URL is never part of the message (credentials).
     */
    public const string UNREACHABLE_DATABASE = 'mi_test_unreachable';

    public static function assertIsolatedTestDatabase(string $url): void
    {
        if (1 === preg_match('#^(pdo-)?sqlite3?://#i', $url)) {
            return; // local test file (parse_url() cannot parse sqlite:///path)
        }
        $database = 1 === preg_match('#^[a-z0-9+.-]+://[^/]*/([^?]*)#i', $url, $match) ? rawurldecode($match[1]) : '';
        if (1 !== preg_match('/^mi_test_[a-z0-9_]{1,56}$/', $database)) {
            throw new \LogicException(\sprintf('Refusing the test database "%s": server tests only run against an isolated throwaway database mi_test_*.', preg_replace('/[^A-Za-z0-9_.-]/', '?', $database)));
        }
        $owned = getenv('MI_DB_CHECK_OWNED_DATABASE');
        if (self::UNREACHABLE_DATABASE !== $database && $database !== $owned) {
            throw new \LogicException(\sprintf('Refusing the test database "%s": it is not the throwaway database named in MI_DB_CHECK_OWNED_DATABASE.', $database));
        }
    }

    /**
     * @return array{database_url?: string, journal_url?: string, insight?: array<string, mixed>, token?: string, messenger?: array<string, mixed>, extensions?: array<string, array<string, mixed>>, without_insight?: bool, second_connection?: bool, connection_aliases?: array<string, string>, entity_manager_connections?: array<string, string>, monolog?: bool, profiler?: bool, inbox_fault?: bool, interop_decorator?: bool, dynamic_senders?: string, controllable_lock?: bool, naive_pause_listener?: bool, relay_transport?: string, backend?: bool, without_xlsx?: bool}
     */
    public static function optionsFromEnvironment(): array
    {
        $json = $_SERVER['MI_TEST_KERNEL_OPTIONS'] ?? $_ENV['MI_TEST_KERNEL_OPTIONS'] ?? getenv('MI_TEST_KERNEL_OPTIONS');
        if (!\is_string($json) || '' === $json) {
            return [];
        }
        $options = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        if (!\is_array($options)) {
            return [];
        }
        $result = [];
        foreach (['database_url', 'journal_url', 'token'] as $key) {
            if (\is_string($options[$key] ?? null)) {
                $result[$key] = $options[$key];
            }
        }
        if (true === ($options['without_insight'] ?? null)) {
            $result['without_insight'] = true;
        }
        if (true === ($options['inbox_fault'] ?? null)) {
            $result['inbox_fault'] = true; // I5 in worker processes
        }
        if (\is_string($options['dynamic_senders'] ?? null)) {
            $result['dynamic_senders'] = $options['dynamic_senders'];
        }
        if (true === ($options['controllable_lock'] ?? null)) {
            $result['controllable_lock'] = true;
        }
        if (true === ($options['naive_pause_listener'] ?? null)) {
            $result['naive_pause_listener'] = true;
        }
        if (\is_string($options['relay_transport'] ?? null)) {
            $result['relay_transport'] = $options['relay_transport'];
        }
        if (true === ($options['backend'] ?? null)) {
            $result['backend'] = true;
        }
        if (true === ($options['without_xlsx'] ?? null)) {
            $result['without_xlsx'] = true; // the export service as without openspout/openspout
        }
        foreach (['insight', 'messenger'] as $key) {
            if (\is_array($options[$key] ?? null)) {
                $result[$key] = self::stringKeyed($options[$key]);
            }
        }
        if (\is_array($options['extensions'] ?? null)) {
            $extensions = [];
            foreach ($options['extensions'] as $name => $config) {
                if (\is_string($name) && \is_array($config)) {
                    $extensions[$name] = self::stringKeyed($config);
                }
            }
            $result['extensions'] = $extensions;
        }

        return $result;
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            if (\is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new DoctrineMigrationsBundle();
        if (true !== ($this->options['without_insight'] ?? false)) {
            yield new VivaceMessengerInsightBundle(); // variant A of the measurements runs without the bundle
        }
        // isolated variants with optional application bundles (dev dependencies only)
        if (true === ($this->options['monolog'] ?? false)) {
            yield new \Symfony\Bundle\MonologBundle\MonologBundle();
        }
        if (true === ($this->options['profiler'] ?? false) || true === ($this->options['backend'] ?? false)) {
            yield new \Symfony\Bundle\TwigBundle\TwigBundle();
        }
        if (true === ($this->options['profiler'] ?? false)) {
            yield new \Symfony\Bundle\WebProfilerBundle\WebProfilerBundle();
        }
        if (true === ($this->options['backend'] ?? false)) {
            // the bundles of a Vivace admin with its theme (manual registration without Flex)
            yield new \Symfony\Bundle\SecurityBundle\SecurityBundle();
            yield new \Symfony\UX\StimulusBundle\StimulusBundle();
            yield new \Knp\Bundle\MenuBundle\KnpMenuBundle();
            yield new \Vivace\Exporter\Bridge\Symfony\VivaceExporterBundle();
            yield new \Vivace\Form\Bridge\Symfony\VivaceFormBundle();
            yield new \Vivace\Twig\Bridge\Symfony\VivaceTwigBundle();
            yield new \Vivace\BlockBundle\VivaceBlockBundle();
            yield new \Vivace\AdminBundle\VivaceAdminBundle();
            yield new \Vivace\AdminORMBundle\VivaceAdminORMBundle();
            yield new \Vivace\AdminlteThemeBundle\VivaceAdminlteThemeBundle();
        }
    }

    /**
     * The bundle routes and the routes of the Vivace admin under the administrative prefix, as an application imports
     * them.
     */
    private function configureRoutes(\Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void
    {
        if (true !== ($this->options['backend'] ?? false)) {
            return;
        }
        $routes->import('.', 'vivace_messenger_insight')->prefix('/admin');
        $routes->import('@VivaceAdminBundle/Resources/config/routing/vivace_admin.php')->prefix('/admin');
        $routes->import('.', 'vivace_admin')->prefix('/admin');
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public static function varDir(): string
    {
        return \dirname(__DIR__, 2).'/var';
    }

    public function token(): string
    {
        return $this->options['token'] ?? 'default';
    }

    public function stateDir(): string
    {
        return self::varDir().'/test/'.$this->token();
    }

    /**
     * Per option set and per absolute location: a container compiled in one place carries absolute paths that are
     * invalid in another, for example when var/ is shared between the host and a container.
     */
    public function getCacheDir(): string
    {
        return self::varDir().'/cache/'.$this->environment.'/'.substr(hash('sha256', json_encode($this->options, \JSON_THROW_ON_ERROR).'|'.__DIR__), 0, 16);
    }

    public function getLogDir(): string
    {
        return self::varDir().'/log';
    }

    /**
     * Service aliases on Doctrine connections (an application compiler pass that runs before the journal
     * connection pass), to check that independence is judged on resolved services, not on service id strings.
     */
    protected function build(ContainerBuilder $container): void
    {
        // the public runtime services and selected internals for the tests (only when the bundle registered
        // them; DI is the product API, public aliases exist only in this test application)
        $container->addCompilerPass(new class implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                // the public service API by class (autowiring); a missing class alias makes the test fail
                foreach (\Vivace\MessengerInsightBundle\Tests\Integration\PublicApiTest::SERVICES as $class) {
                    if ($container->has($class)) {
                        $container->setAlias('mi_test.api.'.$class, $class)->setPublic(true);
                    }
                }
                // the native serializer with its type map of the serialized type names (doctor acceptance)
                if ($container->has('messenger.transport.symfony_serializer')) {
                    $container->setAlias('mi_test.symfony_serializer', 'messenger.transport.symfony_serializer')->setPublic(true);
                }
                foreach (['message_actions', 'queue_inspector', 'worker_registry', 'audit_repository', 'locks', 'sender_guard', 'worker_monitor', 'transport_registry', 'audit_writer', 'scheduler.inspector', 'scheduler.history', 'scheduler.pause_manager', 'scheduler.task_trigger', 'scheduler.pause_store', 'scheduler.run_ids', 'scheduler.receivers', 'read.executions', 'journal.recorder', 'statistics.provider', 'statistics.snapshots', 'execution_deletion', 'read.audit', 'statistics.snapshot_cache', 'read.filter_options', 'journal_pruner'] as $name) {
                    if ($container->has('vivace_messenger_insight.'.$name)) {
                        $container->setAlias('mi_test.'.$name, 'vivace_messenger_insight.'.$name)->setPublic(true);
                    }
                }
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, -20);
        if (\is_string($this->options['dynamic_senders'] ?? null)) {
            // application routing that adds a sender at dispatch time
            $container->register('mi_test.dynamic_senders', Service\DynamicSendersLocator::class)
                ->setDecoratedService('messenger.senders_locator')
                ->setArguments([new \Symfony\Component\DependencyInjection\Reference('.inner'), new \Symfony\Component\DependencyInjection\Reference('messenger.receiver_locator'), $this->options['dynamic_senders']]);
        }
        if (true === ($this->options['controllable_lock'] ?? false)) {
            // an expiring lock store with deterministic lease loss (lock resource "mi_test")
            $container->register('mi_test.controllable_lock_store', Service\ControllableLockStore::class);
            $container->register('lock.mi_test.factory', \Symfony\Component\Lock\LockFactory::class)
                ->setArguments([new \Symfony\Component\DependencyInjection\Reference('mi_test.controllable_lock_store')]);
        }
        if (true === ($this->options['without_xlsx'] ?? false)) {
            // the export service of an installation without the optional openspout/openspout package (the
            // real installation without it: testsuite without-openspout)
            $container->addCompilerPass(new class implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->getDefinition('vivace_messenger_insight.export.journal')->setArgument('$xlsxAvailable', false);
                }
            });
        }
        if (true === ($this->options['naive_pause_listener'] ?? false)) {
            // negative control: a pause on PreRunEvent without phase binding
            $container->register('mi_test.naive_pause_listener', Scheduler\NaivePauseListener::class)
                ->addTag('kernel.event_subscriber');
        }
        if (true === ($this->options['interop_decorator'] ?? false)) {
            // review R6: an application decorator of the native InteropSerializer service
            $container->register('mi_test.interop_decorator', Service\DecoratingSerializer::class)
                ->setDecoratedService('messenger.transport.interop_serializer')
                ->setArguments([new \Symfony\Component\DependencyInjection\Reference('.inner')]);
        }
        if (true === ($this->options['inbox_fault'] ?? false)) {
            // I5: the inbox observers get a failing delivery lookup (after the InboxObservationPass)
            $container->addCompilerPass(new class implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->register('mi_test.faulty_current_delivery', Service\FaultyCurrentDelivery::class);
                    foreach ($container->getDefinitions() as $id => $definition) {
                        if (str_starts_with($id, '.vivace_messenger_insight.inbox_observer.')) {
                            $definition->replaceArgument(1, new \Symfony\Component\DependencyInjection\Reference('mi_test.faulty_current_delivery'));
                        }
                    }
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
        }
        $aliases = $this->options['connection_aliases'] ?? [];
        $managers = $this->options['entity_manager_connections'] ?? [];
        if ([] === $aliases && [] === $managers) {
            return;
        }
        $container->addCompilerPass(new class($aliases, $managers) implements \Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
            /**
             * @param array<string, string> $aliases
             * @param array<string, string> $managers entity manager name => service id used as its connection
             */
            public function __construct(private readonly array $aliases, private readonly array $managers)
            {
            }

            public function process(ContainerBuilder $container): void
            {
                foreach ($this->aliases as $id => $target) {
                    $container->removeDefinition($id);
                    $container->setAlias($id, $target)->setPublic(true);
                }
                foreach ($this->managers as $manager => $connection) {
                    $container->getDefinition('doctrine.orm.'.$manager.'_entity_manager')->replaceArgument(0, new \Symfony\Component\DependencyInjection\Reference($connection));
                }
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()
            ->set('mi_test.state_dir', $this->stateDir())
            ->set('mi_test.database_url', $this->options['database_url'] ?? 'sqlite:///'.$this->stateDir().'/app.db')
            ->set('mi_test.journal_url', $this->options['journal_url'] ?? null)
            ->set('mi_test.relay_transport', $this->options['relay_transport'] ?? 'async');
        $container->import(__DIR__.'/config/framework.php');
        // schema editor API only where available: DBAL 4.5+ (lower bounds: ORM 3.8, DBAL 4.3)
        $orm = ['auto_mapping' => false] + ((new \ReflectionClass(\Doctrine\DBAL\Schema\Schema::class))->hasMethod('edit') ? ['use_schema_editor_api' => true] : []);
        if (true === ($this->options['second_connection'] ?? false)) {
            // two business connections, two entity managers, a dedicated (EM-free) journal connection
            $second = isset($this->options['database_url']) ? '%mi_test.database_url%' : 'sqlite:///'.$this->stateDir().'/second.db';
            $journal = isset($this->options['database_url']) ? '%mi_test.database_url%' : 'sqlite:///'.$this->stateDir().'/journal.db';
            $container->extension('doctrine', [
                'dbal' => ['default_connection' => 'default', 'connections' => ['default' => ['url' => '%mi_test.database_url%'], 'second' => ['url' => $second], 'journal_dedicated' => ['url' => $journal]]],
                'orm' => ['default_entity_manager' => 'default', 'entity_managers' => ['default' => ['connection' => 'default'] + $orm, 'second' => ['connection' => 'second'] + $orm]],
            ]);
        } else {
            $container->extension('doctrine', ['dbal' => ['url' => '%mi_test.database_url%'], 'orm' => $orm]);
        }
        $container->import(__DIR__.'/config/services.php');
        if (true === ($this->options['monolog'] ?? false)) {
            // a real application logger: MonologBundle owns "logger"; one in-memory handler records every channel
            $container->services()->remove('logger');
            $container->extension('monolog', ['handlers' => ['main' => ['type' => 'test', 'level' => 'debug']]]);
        }
        if (true === ($this->options['profiler'] ?? false)) {
            $container->extension('framework', ['profiler' => ['enabled' => true, 'collect' => true]]);
            $container->extension('web_profiler', ['toolbar' => false]);
            $container->extension('twig', []);
            $container->extension('doctrine', ['dbal' => ['profiling' => true]]); // the application profiles its business connection
        }
        if (true !== ($this->options['without_insight'] ?? false)) {
            $container->import(__DIR__.'/config/insight.php');
        }
        if (true === ($this->options['backend'] ?? false)) {
            $container->import(__DIR__.'/config/backend.php');
        }
        if (isset($this->options['journal_url'])) {
            $container->extension('doctrine', ['dbal' => ['connections' => ['insight_journal' => ['url' => '%mi_test.journal_url%']]]]);
            $container->extension('vivace_messenger_insight', ['journal' => ['connection' => 'insight_journal']]);
        }
        if (isset($this->options['insight'])) {
            $container->extension('vivace_messenger_insight', $this->options['insight']);
        }
        foreach ($this->options['extensions'] ?? [] as $extension => $config) {
            $container->extension($extension, $config);
        }
        if (isset($this->options['messenger'])) {
            $container->extension('framework', ['messenger' => $this->options['messenger']]);
        }
    }
}
