<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Vivace\MessengerInsightBundle\DependencyInjection\InboxObservationPass;
use Vivace\MessengerInsightBundle\DependencyInjection\JournalConnectionPass;
use Vivace\MessengerInsightBundle\DependencyInjection\MessageTypeNamePass;
use Vivace\MessengerInsightBundle\DependencyInjection\SchedulerIntegrationPass;
use Vivace\MessengerInsightBundle\DependencyInjection\StampPolicyPass;
use Vivace\MessengerInsightBundle\DependencyInjection\TransportRegistryPass;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeSecondType;
use Vivace\MessengerInsightBundle\Metadata\LabelResolverInterface;
use Vivace\MessengerInsightBundle\Metadata\TagResolverInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\abstract_arg;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Messenger Insight bundle: configuration tree, service loading and prepends live in the classic
 * HttpKernel AbstractBundle [tech-decisions/TD-003]; no separate Extension/Configuration classes.
 *
 * Parts: data model, attributes and stamps, tracking policy, native Messenger integration, journal recorder, report
 * channel, capture and privacy, runtime and transport actions, scheduler integration, backend, statistics, retention and
 * exports. Configuration keys are only ever added.
 */
final class VivaceMessengerInsightBundle extends AbstractBundle
{
    public const string JOURNAL_CONNECTION = 'messenger_insight_journal';

    /** Concept limits: the configuration may only lower them. */
    private const array LIMITS = [
        'label_length' => 500,
        'max_tags' => 10,
        'tag_length' => 64,
        'payload_bytes' => 65536,
        'handler_result_bytes' => 16384,
        'handler_details_bytes' => 131072,
        'error_message_bytes' => 8192,
        'error_details_bytes' => 32768,
        'stacktrace_frames' => 20,
        'normalization_depth' => 3,
    ];

    /** @var list<string> exactly three product modes [tech-decisions/TD-075]; no "interop_trusted" */
    public const array STAMP_MODES = ['native', 'interop', 'none'];

    /** Interop options with their configuration info. */
    private const array INTEROP_OPTIONS = [
        'accept_headers' => 'Take over x-insight-* observation headers received on this transport (off by default; only for trusted producers).',
        'export_labels' => 'Export the redacted label as x-insight-label.',
        'import_labels' => 'Take over x-insight-label as the lowest label source; requires accept_headers.',
        'export_tags' => 'Export the redacted tags as x-insight-tags.',
        'import_tags' => 'Add suitable x-insight-tags after the local tags; reserved technical tags are never imported; requires accept_headers.',
        'export_schedule_run_id' => 'Export x-insight-schedule-run-id as external correlation information (run id only, never imported).',
    ];

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new JournalConnectionPass());
        $container->addCompilerPass(new StampPolicyPass());
        $container->addCompilerPass(new InboxObservationPass());
        // after the native MessengerPass (bus middleware iterators, failure transport locators)
        $container->addCompilerPass(new TransportRegistryPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
        // after the native AddScheduleMessengerPass: reads the registered schedules and scheduler transports
        $container->addCompilerPass(new SchedulerIntegrationPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -20);
        // after the native MessengerPass: its type map of the serialized type names
        $container->addCompilerPass(new MessageTypeNamePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -30);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $limits = $definition->rootNode()->children()->arrayNode('limits')->info('Capture limits; may only be lowered.')->addDefaultsIfNotSet()->children();
        foreach (self::LIMITS as $key => $default) {
            $limits->integerNode($key)->defaultValue($default)->min(1)->max($default)->end();
        }

        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')
                    ->info('Static kill-switch: false = no tracking and no tracking contexts; the Doctrine mapping and the public stamp classes stay. A static boolean only (no env placeholder); a change needs a container rebuild and a worker restart.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('application_version')->defaultNull()->end()
                ->arrayNode('tracking')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('async')->info('Worker processing tracked by default.')->defaultTrue()->end()
                        ->booleanNode('sync')->info('Synchronous processing tracked by default; opt-in per message with #[Tracked(sync: true)].')->defaultFalse()->end()
                        ->booleanNode('auto_trace')->info('Automatic TraceStamp creation; independent of tracking policy, stamp policy and header acceptance.')->defaultTrue()->end()
                        ->arrayNode('exclude')
                            ->info('Message classes or interfaces excluded from tracking (lowest priority).')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(static fn (mixed $v): bool => !\is_string($v) || (!class_exists($v) && !interface_exists($v)))
                                    ->thenInvalid('Unknown class or interface %s.')
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('capture_payload')->info('Payload capture default (off).')->defaultFalse()->end()
                        ->booleanNode('capture_handler_results')->info('Handler result capture default (off).')->defaultFalse()->end()
                        ->booleanNode('capture_stacktrace')->info('Stack frames without arguments.')->defaultTrue()->end()
                        ->booleanNode('capture_memory')->info('Indicative memory peak and handler memory deltas.')->defaultTrue()->end()
                        ->scalarNode('report_cache_pool')
                            ->info('Cache pool of the report channel; must be shared by the receiving process and its executors.')
                            ->defaultValue('cache.messenger_insight.reports')
                            ->cannotBeEmpty()
                        ->end()
                        ->integerNode('report_ttl')->info('Seconds from the finished report.')->defaultValue(300)->min(1)->end()
                        ->integerNode('report_max_bytes')->info('Total encoded report size limit incl. metadata and truncation marks; may only be lowered.')->defaultValue(262144)->min(16384)->max(262144)->end()
                    ->end()
                ->end()
                ->arrayNode('journal')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('connection')
                            ->info('"auto": own DoctrineBundle connection derived from the connection of the entity manager; or the name of an explicitly configured, independent connection.')
                            ->defaultValue('auto')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('entity_manager')->info('Entity manager that maps the three Insight tables.')->defaultValue('default')->cannotBeEmpty()->end()
                        ->arrayNode('retry')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->integerNode('max_retries')->info('At most one additional insert with the same execution id.')->defaultValue(1)->min(0)->max(1)->end()
                            ->end()
                        ->end()
                        ->arrayNode('circuit_breaker')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->integerNode('failure_threshold')->info('Consecutive journal failures that open the breaker (1 to 10).')->defaultValue(3)->min(1)->max(10)->end()
                                ->integerNode('cooldown')->info('Seconds without insert attempts (1 to 300).')->defaultValue(30)->min(1)->max(300)->end()
                            ->end()
                        ->end()
                        ->arrayNode('timeouts')
                            ->info('Journal connection time budgets in seconds: connect, network read (pdo_mysql: mysqlnd.net_read_timeout only around the journal connect), InnoDB lock wait. No hard runtime guarantee for every driver operation.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('connect')->info('1 to 10 s.')->defaultValue(2)->min(1)->max(10)->end()
                                ->integerNode('read')->info('Per SQL operation, not a total duration of a journal write (1 to 30 s).')->defaultValue(5)->min(1)->max(30)->end()
                                ->integerNode('lock_wait')->info('1 to 10 s.')->defaultValue(2)->min(1)->max(10)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('mailer')
                    ->info('Mail label and tag integration.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->booleanNode('subject_in_label')->defaultTrue()->end()
                        ->booleanNode('recipient_in_label')->defaultFalse()->end()
                        ->booleanNode('recipient_count_in_label')->defaultTrue()->end()
                    ->end()
                ->end()
                ->arrayNode('workers')
                    ->info('Worker registry in the cache. Seconds; filesystem pools are single-host only.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->scalarNode('cache_pool')->info('Shared by every process of every host that consumes (Redis or another shared pool for several hosts).')->defaultValue('cache.messenger_insight.workers')->cannotBeEmpty()->end()
                        ->integerNode('heartbeat_interval')->info('Heartbeat write without changes, at native events only.')->defaultValue(15)->min(1)->max(3600)->end()
                        ->integerNode('update_interval')->info('Throttle of the collected changes.')->defaultValue(2)->min(1)->max(300)->end()
                        ->integerNode('stale_after')->defaultValue(60)->min(2)->max(86400)->end()
                        ->integerNode('stalled_after')->info('A known active delivery older than this: possibly hanging.')->defaultValue(1800)->min(2)->max(604800)->end()
                        ->integerNode('idle_ttl')->defaultValue(600)->min(2)->max(604800)->end()
                        ->integerNode('busy_ttl')->defaultValue(86400)->min(2)->max(604800)->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $w): bool => !($w['update_interval'] <= $w['heartbeat_interval'] && $w['heartbeat_interval'] < $w['stale_after'] && $w['stale_after'] <= $w['idle_ttl'] && $w['idle_ttl'] <= $w['busy_ttl'] && $w['stalled_after'] <= $w['busy_ttl']))
                        ->thenInvalid('vivace_messenger_insight.workers: required update_interval <= heartbeat_interval < stale_after <= idle_ttl <= busy_ttl and stalled_after <= busy_ttl.')
                    ->end()
                ->end()
                ->arrayNode('locking')
                    ->info('Symfony Lock for the registry index and the administrative actions. Several hosts need a shared store; FlockStore and SemaphoreStore are single-host only.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('store')->info('Name of the lock resource of the application (service lock.<store>.factory).')->defaultValue('default')->cannotBeEmpty()->end()
                        ->scalarNode('namespace')->info('Installation namespace of all Insight locks; default: the container class, identical on every host of one installation.')->defaultNull()->end()
                        ->floatNode('lease')->info('Lease of an action lock in seconds. Expiring stores: an action is only allowed when every single step stays below it (transports.overrides.<name>.operation_timeout).')->defaultValue(30.0)->min(1.0)->max(3600.0)->end()
                    ->end()
                ->end()
                ->arrayNode('transports')
                    ->info('Transport stamp policy, transport inspection and administrative actions. Only transports with an effective stamp mode other than "native" are decorated.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->info('Transport inspection and administrative actions (the stamp policy stays independent of this switch).')->defaultTrue()->end()
                        ->integerNode('count_cache_ttl')->info('Seconds a successful count is reused.')->defaultValue(10)->min(0)->max(3600)->end()
                        ->integerNode('error_cache_ttl')->info('Seconds a failed count is reused.')->defaultValue(5)->min(0)->max(3600)->end()
                        ->integerNode('list_limit')->info('Default listing limit.')->defaultValue(50)->min(1)->max(500)->end()
                        ->integerNode('max_list_limit')->info('Maximum listing limit.')->defaultValue(500)->min(1)->max(500)->end()
                        ->booleanNode('allow_payload_view')->info('Global release of the live payload view.')->defaultTrue()->end()
                        ->booleanNode('allow_remove')->info('Regular remove: opt-in only for suitable, verified transports; failure transports need no opt-in.')->defaultFalse()->end()
                        ->arrayNode('retry_declared_async_transports')
                            ->info('Senders the application explicitly declares as persistent and asynchronous although Insight cannot classify them; the application is responsible for them.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->arrayNode('retry')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->enumNode('routing')->info('Current routing of the native redispatch.')->values(['current'])->defaultValue('current')->end()
                                ->integerNode('batch_limit')->defaultValue(50)->min(1)->max(50)->end()
                            ->end()
                        ->end()
                        ->arrayNode('remove')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('batch_limit')->defaultValue(100)->min(1)->max(100)->end()
                            ->end()
                        ->end()
                        ->integerNode('batch_time_budget')->info('Soft time budget of a batch in seconds; a running native operation is not interrupted.')->defaultValue(15)->min(1)->max(15)->end()
                        ->integerNode('failure_lookup_limit')->info('Loaded messages per failure transport of a reverse lookup.')->defaultValue(500)->min(1)->max(500)->end()
                        ->arrayNode('alias_groups')
                            ->info('Transports addressing the same physical target. Native Doctrine transports with the same connection, table and queue are detected; other aliases must be declared.')
                            ->arrayPrototype()->scalarPrototype()->cannotBeEmpty()->end()->end()
                        ->end()
                        ->enumNode('stamp_mode')->info('native: Insight stamps as native stamps; interop: only x-insight-* headers through the native InteropSerializer; none: no Insight stamp and no Insight header, strictly.')->values(self::STAMP_MODES)->defaultValue('native')->end()
                        ->append(self::interopNode(false))
                        ->arrayNode('overrides')
                            ->info('Per configured Messenger transport (by name).')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->arrayPrototype()
                                ->children()
                                    ->booleanNode('auto_trace')->info('Automatic trace continuation for messages received on this transport; null inherits tracking.auto_trace.')->defaultNull()->end()
                                    ->enumNode('stamp_mode')->values([...self::STAMP_MODES, null])->defaultNull()->end()
                                    ->append(self::interopNode(true))
                                    ->booleanNode('allow_remove')->info('Regular remove opt-in of this transport; null inherits transports.allow_remove.')->defaultNull()->end()
                                    ->floatNode('operation_timeout')->info('Seconds within which every native operation of this transport reliably ends, declared by the application; required for actions with an expiring lock store.')->defaultNull()->min(0.001)->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $t): bool => $t['list_limit'] > $t['max_list_limit'])
                        ->thenInvalid('vivace_messenger_insight.transports: list_limit must not exceed max_list_limit.')
                    ->end()
                ->end()
                ->arrayNode('scheduler')
                    ->info('Integration of the native Symfony Scheduler (optional package symfony/scheduler).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('enabled')->info('auto: only with an available and active native scheduler; true without one is a configuration error; false disables only the Insight integration (the native scheduler stays unchanged).')->values(['auto', true, false])->defaultValue('auto')->end()
                        ->arrayNode('trigger')
                            ->info('Manual task trigger (asynchronous dispatch of the generated messages).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->scalarNode('default_transport')->info('Fallback transport for tasks without explicit task transports and without asynchronous routing; null refuses such tasks.')->defaultValue('async')->end()
                                ->booleanNode('allow_transport_override')->info('Allows naming a target transport per trigger, limited to allowed_transports.')->defaultFalse()->end()
                                ->arrayNode('allowed_transports')->scalarPrototype()->cannotBeEmpty()->end()->end()
                                ->arrayNode('excluded_tasks')
                                    ->info('"<schedule>" or "<schedule>:<task id>" excluded from manual triggers, e.g. tasks that depend on native scheduler events, callbacks or checkpoints.')
                                    ->scalarPrototype()->cannotBeEmpty()->end()
                                ->end()
                                ->integerNode('max_messages')->info('Maximum generated messages per trigger; more are detected before the first send and nothing is sent.')->defaultValue(Scheduling\TaskTrigger::MAX_MESSAGES)->min(1)->max(Scheduling\TaskTrigger::MAX_MESSAGES)->end()
                                ->booleanNode('allow_dynamic_providers')->info('Explicit release of manual triggers for callback and own message providers (their message generation runs application code).')->defaultFalse()->end()
                            ->end()
                        ->end()
                        ->arrayNode('pause')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('cache_ttl')->info('Seconds a process reuses the read pause state; no immediate global effect.')->defaultValue(5)->min(0)->max(300)->end()
                                ->enumNode('failure_strategy')->info('On a pause store failure the last known state applies, including expiry.')->values(['last_known'])->defaultValue('last_known')->end()
                                ->enumNode('initial_failure_strategy')->info('Without a known state: allow (fail-open) or deny (fail-closed).')->values(['allow', 'deny'])->defaultValue('allow')->end()
                            ->end()
                        ->end()
                        ->arrayNode('history')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('list_limit')->info('Observed runs per list.')->defaultValue(Scheduling\ScheduleHistoryProvider::DEFAULT_LIMIT)->min(1)->max(Scheduling\ScheduleHistoryProvider::DEFAULT_LIMIT)->end()
                                ->integerNode('next_runs')->info('Next regular run dates per task.')->defaultValue(5)->min(1)->max(5)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('flow')
                    ->info('FlowResolver limits; may only be lowered.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_nodes')->defaultValue(Flow\FlowResolver::MAX_NODES)->min(1)->max(Flow\FlowResolver::MAX_NODES)->end()
                        ->integerNode('max_depth')->defaultValue(Flow\FlowResolver::MAX_DEPTH)->min(1)->max(Flow\FlowResolver::MAX_DEPTH)->end()
                    ->end()
                ->end()
                ->arrayNode('retention')
                    ->info('Retention enforced by messenger:insight:prune per execution outcome and for the audit (durations: 15s, 5min, 2h, 14d, 2w, 3m; a month is 30 days; at least one hour).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append(self::durationNode('handled', '14d', 3600))
                        ->append(self::durationNode('retrying', '30d', 3600))
                        ->append(self::durationNode('failed', '90d', 3600))
                        ->append(self::durationNode('skipped', '7d', 3600))
                        ->append(self::durationNode('audit', '365d', 3600))
                        ->integerNode('keep_per_task')->info('Newest observed runs per scheduler task that are kept with all their executions.')->defaultValue(10)->min(1)->max(Retention\PruneRequest::MAX_KEEP_PER_TASK)->end()
                        ->append(self::durationNode('orphan_min_age', '30d', 86400)->info('Minimum age of the last observed run before an explicit orphan cleanup may delete the history of a removed task.'))
                    ->end()
                ->end()
                ->arrayNode('prune')
                    ->info('Batches and soft time budget of messenger:insight:prune.')
                    ->addDefaultsIfNotSet()
                    ->validate()
                        ->ifTrue(static fn (array $prune): bool => $prune['batch_size'] > $prune['max_batch_size'])
                        ->thenInvalid('prune.batch_size must not exceed prune.max_batch_size.')
                    ->end()
                    ->children()
                        ->integerNode('batch_size')->info('Executions or audit entries per batch; a batch is deleted in statements of at most 1000 ids.')->defaultValue(5000)->min(1)->max(20000)->end()
                        ->integerNode('max_batch_size')->info('Largest batch size accepted by --batch-size.')->defaultValue(20000)->min(1)->max(20000)->end()
                        ->integerNode('max_runtime')->info('Soft time budget in seconds: the running batch is completed, then the run ends; the next run continues.')->defaultValue(120)->min(1)->max(Retention\PruneRequest::MAX_RUNTIME)->end()
                    ->end()
                ->end()
                ->arrayNode('export')
                    ->info('Row limits of the backend exports; a larger result is refused or exported only as an explicitly confirmed, marked limited export.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('csv_limit')->defaultValue(100000)->min(1)->max(1000000)->end()
                        ->integerNode('json_limit')->defaultValue(100000)->min(1)->max(1000000)->end()
                        ->integerNode('xlsx_limit')->defaultValue(25000)->min(1)->max(100000)->end()
                    ->end()
                ->end()
                ->arrayNode('admin')
                    ->info('Backend in the Vivace admin; disabling it never affects the core or the mapping.')
                    ->canBeDisabled()
                    ->children()
                        ->scalarNode('menu_group')->info('Label of the menu group in the sidebar of the Vivace admin.')->defaultValue('Messenger')->cannotBeEmpty()->end()
                        ->booleanNode('role_hierarchy')->info('Prepend the collective role ROLE_MESSENGER_INSIGHT_ADMIN with every backend role to the role hierarchy.')->defaultTrue()->end()
                        ->scalarNode('timezone')
                            ->info('Time zone of the backend (dates, calendar windows, statistics buckets); null: the PHP default time zone.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $zone): bool => null !== $zone && (!\is_string($zone) || !\in_array($zone, \DateTimeZone::listIdentifiers(), true)))
                                ->thenInvalid('Unknown time zone %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * A duration option (15s, 5min, 2h, 14d, 2w, 3m) with a lower bound, validated when the container is built.
     */
    private static function durationNode(string $name, string $default, int $minimum): ScalarNodeDefinition
    {
        $node = new ScalarNodeDefinition($name);
        $node->defaultValue($default)
            ->cannotBeEmpty()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || (Retention\Duration::seconds($value) ?? 0) < $minimum)
                ->thenInvalid(\sprintf('Invalid duration %%s: use 15s, 5min, 2h, 14d, 2w or 3m (a month is 30 days), at least %s.', 3600 === $minimum ? 'one hour' : 'one day'))
            ->end();

        return $node;
    }

    /**
     * Interop header options: everything off by default, separately per direction. In an
     * override every option may be null (inherit the default).
     */
    private static function interopNode(bool $nullable): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('interop');
        if (!$nullable) {
            $node->addDefaultsIfNotSet();
        }
        $children = $node->children();
        foreach (self::INTEROP_OPTIONS as $option => $info) {
            $boolean = $children->booleanNode($option)->info($info);
            $nullable ? $boolean->defaultNull() : $boolean->defaultFalse();
        }

        return $node;
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Prepends run before the tree is processed: read the raw values defensively.
        $enabled = true;
        $entityManager = 'default';
        $connection = 'auto';
        /** @var array<string, mixed> $admin */
        $admin = [];
        foreach ($builder->getExtensionConfig('vivace_messenger_insight') as $config) {
            if (!\is_array($config)) {
                continue;
            }
            $enabled = \is_bool($config['enabled'] ?? null) ? $config['enabled'] : $enabled;
            $journal = \is_array($config['journal'] ?? null) ? $config['journal'] : [];
            $entityManager = \is_string($journal['entity_manager'] ?? null) ? $journal['entity_manager'] : $entityManager;
            $connection = \is_string($journal['connection'] ?? null) ? $journal['connection'] : $connection;
            $raw = $config['admin'] ?? null;
            if (\is_array($raw)) {
                foreach ($raw as $key => $value) {
                    if (\is_string($key)) {
                        $admin[$key] = $value;
                    }
                }
            } elseif (\is_bool($raw)) {
                $admin['enabled'] = $raw;
            }
        }

        // Mapping and Insight-only types stay registered with the kill-switch.
        $builder->prependExtensionConfig('doctrine', [
            'dbal' => ['types' => [
                UtcDateTimeMsType::NAME => UtcDateTimeMsType::class,
                UtcDateTimeSecondType::NAME => UtcDateTimeSecondType::class,
            ]],
            // named after the bundle, so that DoctrineBundle's auto_mapping does not map the bundle a second time
            // with the conventional prefix of a bundle (Vivace\MessengerInsightBundle\Entity)
            'orm' => ['entity_managers' => [$entityManager => ['mappings' => ['VivaceMessengerInsightBundle' => [
                'type' => 'xml',
                'dir' => $this->getPath().'/config/doctrine',
                'prefix' => 'Vivace\MessengerInsightBundle',
                'is_bundle' => false,
            ]]]]],
        ]);

        if (!$enabled) {
            return;
        }
        // Report channel: filesystem pool as single-host default; the application may override it.
        $builder->prependExtensionConfig('framework', ['cache' => ['pools' => [
            'cache.messenger_insight.reports' => ['adapter' => 'cache.adapter.filesystem'],
            // worker registry [tech-decisions/TD-041] and count cache: default adapter of cache.app; several hosts need
            // a
            // shared adapter and the same cache namespace (framework.cache.prefix_seed)
            'cache.messenger_insight.workers' => ['adapter' => 'cache.app'],
            'cache.messenger_insight.transports' => ['adapter' => 'cache.app'],
            // shared statistics snapshots [tech-decisions/TD-095]; several hosts need a shared adapter
            'cache.messenger_insight.snapshots' => ['adapter' => 'cache.app'],
        ]]]);

        if ('auto' === $connection) {
            $this->prependJournalConnection($builder, $entityManager);
        }
        Backend\BackendIntegration::prepend($builder, $enabled, $admin);
    }

    /**
     * Settings of the derived journal connection: the connection parameters of the source are kept
     * (driver, host, credentials, driver options, server version, session initialization through driver options), but
     * nothing that would couple the journal to the business session or copy journal data elsewhere:
     *  - no logging and no profiling (the insert parameters contain payloads and handler results);
     *  - no persistent connection (could share the server session with the business connection);
     *  - no read replicas and no wrapper class (primary connection, plain DBAL connection; the journal writes only);
     *  - auto-commit on (independent single-statement inserts).
     * The application's own connection settings stay unchanged; explicit journal connections are used as configured.
     *
     * @param array<mixed> $source
     *
     * @return array<mixed>
     */
    private static function journalSettings(array $source): array
    {
        unset($source['replicas'], $source['read_replicas'], $source['keep_replica'], $source['keep_slave'], $source['slaves'], $source['wrapper_class']);
        $source['logging'] = false;
        $source['profiling'] = false;
        $source['profiling_collect_backtrace'] = false;
        $source['persistent'] = false;
        $source['auto_commit'] = true;
        if (\is_array($source['options'] ?? null)) {
            unset($source['options'][\PDO::ATTR_PERSISTENT], $source['options']['PDO::ATTR_PERSISTENT']);
        }

        return $source;
    }

    /**
     * own DoctrineBundle connection with the configuration of the entity manager's connection, declared through
     * the public configuration (no internal DBAL API). Separate connection object = separate session, no coupling to
     * business transactions. The application's default connection stays unchanged.
     */
    private function prependJournalConnection(ContainerBuilder $builder, string $entityManager): void
    {
        $dbal = [];
        $orm = [];
        foreach ($builder->getExtensionConfig('doctrine') as $config) {
            if (!\is_array($config)) {
                continue;
            }
            if (\is_array($config['dbal'] ?? null)) {
                $dbal = array_replace_recursive($dbal, $config['dbal']);
            }
            if (\is_array($config['orm'] ?? null)) {
                $orm = array_replace_recursive($orm, $config['orm']);
            }
        }
        if (\is_array($dbal['connections'] ?? null)) {
            $connections = $dbal['connections'];
        } else {
            $short = array_diff_key($dbal, array_flip(['types', 'default_connection', 'driver_schemes', 'connections']));
            $connections = [] === $short ? [] : ['default' => $short];
        }
        if (isset($connections[self::JOURNAL_CONNECTION])) {
            // the application already configures a connection under the automatic name: merging both silently would
            // mix the derived settings with foreign ones
            throw new \LogicException(\sprintf('A Doctrine connection named "%s" already exists. With journal.connection "auto" Insight derives this connection itself; configure a dedicated connection under another name and set journal.connection to it.', self::JOURNAL_CONNECTION));
        }
        if ([] === $connections) {
            return; // nothing to derive from: the pass reports the missing journal connection
        }
        $explicitDefault = \is_string($dbal['default_connection'] ?? null) ? $dbal['default_connection'] : null;
        $default = $explicitDefault ?? (string) array_key_first($connections);
        $managers = \is_array($orm['entity_managers'] ?? null) ? $orm['entity_managers'] : [];
        $managerConnection = \is_array($managers[$entityManager] ?? null) && \is_string($managers[$entityManager]['connection'] ?? null)
            ? $managers[$entityManager]['connection']
            : (\is_string($orm['connection'] ?? null) ? $orm['connection'] : $default);
        $source = $connections[$managerConnection] ?? null;
        if (!\is_array($source)) {
            return;
        }
        $prepend = ['connections' => [self::JOURNAL_CONNECTION => self::journalSettings($source)]];
        if (null === $explicitDefault) {
            $prepend['default_connection'] = $default; // keep the application's default connection
        }
        $builder->prependExtensionConfig('doctrine', ['dbal' => $prepend]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!\is_bool($config['enabled'])) {
            // services are registered at container build time: an env placeholder cannot switch them at runtime and
            // would otherwise disable the bundle silently (fail early)
            throw new InvalidConfigurationException('vivace_messenger_insight.enabled must be a static boolean; %env()% placeholders are not supported for the kill switch.');
        }
        $enabled = $config['enabled'];
        $builder->setParameter('vivace_messenger_insight.enabled', $enabled);
        // the transport privacy boundaries stay active with the kill-switch [tech-decisions/TD-088]: explicit none,
        // defensive interop
        // decoding (StampPolicyPass); only the active header export/import is switched off there
        // [tech-decisions/TD-082]
        /** @var array{stamp_mode: string, interop: array<string, bool>, overrides: array<string, array{auto_trace: ?bool, stamp_mode: ?string, interop?: array<string, ?bool>}>} $transports */
        $transports = $config['transports'];
        $builder->setParameter('vivace_messenger_insight.transports.default', ['stamp_mode' => $transports['stamp_mode']] + $transports['interop']);
        $overrides = [];
        foreach ($transports['overrides'] as $name => $override) {
            $interop = array_filter($override['interop'] ?? [], static fn (?bool $value): bool => null !== $value);
            if (null !== $override['stamp_mode'] || [] !== $interop) {
                $overrides[$name] = array_filter(['stamp_mode' => $override['stamp_mode']], static fn (?string $value): bool => null !== $value) + $interop;
            }
        }
        foreach ([$transports['interop'], ...array_values($overrides)] as $options) {
            $effective = $options + $transports['interop'];
            if ((($effective['import_labels'] ?? false) || ($effective['import_tags'] ?? false)) && !($effective['accept_headers'] ?? false)) {
                throw new InvalidConfigurationException('vivace_messenger_insight.transports: import_labels and import_tags require accept_headers on the same transport.');
            }
        }
        $builder->setParameter('vivace_messenger_insight.transports.overrides', $overrides);
        $builder->setParameter('vivace_messenger_insight.transports.auto_trace', array_filter(array_map(static fn (array $o): ?bool => $o['auto_trace'], $transports['overrides']), static fn (?bool $value): bool => null !== $value));
        /** @var array{entity_manager: string} $journalConfig */
        $journalConfig = $config['journal'];
        // Physical schema details stay with the mapping, also with the kill-switch (no drift in migration diffs).
        $container->services()
            ->set('vivace_messenger_insight.schema_listener', Doctrine\SchemaListener::class)
            ->args([service('doctrine'), $journalConfig['entity_manager']])
            ->tag('doctrine.event_listener', ['event' => 'postGenerateSchemaTable']);
        // the backend routes stay importable with the kill switch and a disabled backend (then without any route)
        $builder->setParameter('vivace_messenger_insight.backend.active', false);
        $container->services()
            ->set('vivace_messenger_insight.route_loader', Backend\RouteLoader::class)
            ->args(['%vivace_messenger_insight.backend.active%'])
            ->tag('routing.loader');
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            // the doctor reports the kill switch too; with enabled: true it is replaced by the complete definition
            $container->services()->set('vivace_messenger_insight.doctor', Diagnostics\Doctor::class)
                ->args([['enabled' => false, 'bundles' => '%kernel.bundles%', 'backend' => 'killswitch', 'tracking' => ['async' => false, 'sync' => false], 'retention' => [], 'export' => [], 'scheduler' => 'disabled', 'operation_timeouts' => [], 'journal_step' => 0.0, 'workers' => false, 'type_names' => '%'.MessageTypeNamePass::PARAMETER.'%']]);
            $container->services()->set('vivace_messenger_insight.command.doctor', Command\DoctorCommand::class)
                ->args([service('vivace_messenger_insight.doctor')])
                ->tag('console.command');
        }
        if (!$enabled) {
            return; // kill-switch: no tracking service, no middleware, no listener
        }
        /** @var array{connection: string, entity_manager: string, retry: array{enabled: bool, max_retries: int}, circuit_breaker: array{enabled: bool, failure_threshold: int, cooldown: int}, timeouts: array{connect: int, read: int, lock_wait: int}} $journal */
        $journal = $config['journal'];
        /** @var array<string, mixed> $tracking */
        $tracking = $config['tracking'];
        /** @var array{enabled: bool, subject_in_label: bool, recipient_in_label: bool, recipient_count_in_label: bool} $mailer */
        $mailer = $config['mailer'];
        /** @var array{max_nodes: int, max_depth: int} $flow */
        $flow = $config['flow'];
        $journalConnection = 'auto' === $journal['connection'] ? self::JOURNAL_CONNECTION : $journal['connection'];

        $container->parameters()
            ->set('vivace_messenger_insight.application_version', $config['application_version'])
            ->set('vivace_messenger_insight.journal.connection', $journalConnection)
            ->set('vivace_messenger_insight.journal.connection_mode', $journal['connection'])
            ->set('vivace_messenger_insight.journal.entity_manager', $journal['entity_manager'])
            ->set('vivace_messenger_insight.journal.retry_enabled', $journal['retry']['enabled'])
            ->set('vivace_messenger_insight.journal.max_retries', $journal['retry']['max_retries'])
            ->set('vivace_messenger_insight.journal.breaker_enabled', $journal['circuit_breaker']['enabled'])
            ->set('vivace_messenger_insight.journal.breaker_threshold', $journal['circuit_breaker']['failure_threshold'])
            ->set('vivace_messenger_insight.journal.breaker_cooldown', $journal['circuit_breaker']['cooldown'])
            ->set('vivace_messenger_insight.journal.timeouts', $journal['timeouts'])
            ->set('vivace_messenger_insight.tracking.async', $tracking['async'])
            ->set('vivace_messenger_insight.tracking.sync', $tracking['sync'])
            ->set('vivace_messenger_insight.tracking.auto_trace', $tracking['auto_trace'])
            ->set('vivace_messenger_insight.tracking.exclude', $tracking['exclude'])
            ->set('vivace_messenger_insight.tracking.capture_payload', $tracking['capture_payload'])
            ->set('vivace_messenger_insight.tracking.capture_handler_results', $tracking['capture_handler_results'])
            ->set('vivace_messenger_insight.tracking.capture_stacktrace', $tracking['capture_stacktrace'])
            ->set('vivace_messenger_insight.tracking.capture_memory', $tracking['capture_memory'])
            ->set('vivace_messenger_insight.tracking.report_ttl', $tracking['report_ttl'])
            ->set('vivace_messenger_insight.tracking.report_max_bytes', $tracking['report_max_bytes'])
            ->set('vivace_messenger_insight.limits', $config['limits'])
            ->set('vivace_messenger_insight.flow.max_nodes', $flow['max_nodes'])
            ->set('vivace_messenger_insight.flow.max_depth', $flow['max_depth'])
            ->set('vivace_messenger_insight.mailer.enabled', $mailer['enabled'])
            ->set('vivace_messenger_insight.mailer.subject_in_label', $mailer['subject_in_label'])
            ->set('vivace_messenger_insight.mailer.recipient_in_label', $mailer['recipient_in_label'])
            ->set('vivace_messenger_insight.mailer.recipient_count_in_label', $mailer['recipient_count_in_label']);
        \assert(\is_string($tracking['report_cache_pool']));
        $builder->setAlias('vivace_messenger_insight.tracking.report_cache_pool', $tracking['report_cache_pool']);

        $builder->registerForAutoconfiguration(LabelResolverInterface::class)->addTag('vivace_messenger_insight.label_resolver');
        $builder->registerForAutoconfiguration(TagResolverInterface::class)->addTag('vivace_messenger_insight.tag_resolver');

        $container->import('../config/services.php');
        $container->services()
            ->set('vivace_messenger_insight.journal.session_middleware', Journal\JournalSessionMiddleware::class)
            ->args([$journal['timeouts']['connect'], $journal['timeouts']['read'], $journal['timeouts']['lock_wait']])
            ->tag('doctrine.middleware', ['connection' => $journalConnection]);
        $this->loadRuntime($config, $container, $builder);
        $this->loadScheduler($config, $container, $builder);
        $this->loadLifecycle($config, $container, $builder);
        /** @var array{enabled: bool, menu_group: string, role_hierarchy: bool, timezone: ?string} $admin */
        $admin = $config['admin'];
        Backend\BackendIntegration::load($admin, $container, $builder);
    }

    /**
     * Integration of the native scheduler. Without the package, or with scheduler.enabled: false, no
     * scheduler service and no class reference exists; SchedulerIntegrationPass removes the services with "auto"
     * when no native scheduler is active and fails the build with "true".
     *
     * @param array<string, mixed> $config
     */
    private function loadScheduler(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var array{enabled: string|bool, trigger: array{enabled: bool, default_transport: ?string, allow_transport_override: bool, allowed_transports: list<string>, excluded_tasks: list<string>, max_messages: int, allow_dynamic_providers: bool}, pause: array{cache_ttl: int, initial_failure_strategy: string}, history: array{list_limit: int, next_runs: int}} $scheduler */
        $scheduler = $config['scheduler'];
        // the native scheduler.use_messenger_routing as SchedulerIntegrationPass reads it; explained by the doctor
        $builder->setParameter('vivace_messenger_insight.scheduler.messenger_routing', 'unknown');
        if (false === $scheduler['enabled']) {
            $builder->setParameter('vivace_messenger_insight.scheduler.status', 'disabled');

            return;
        }
        // the actually loadable native integration (not the Composer role of the package); whether the native
        // scheduler is active is decided by SchedulerIntegrationPass
        if (!class_exists(\Symfony\Component\Scheduler\Schedule::class)) {
            if (true === $scheduler['enabled']) {
                throw new InvalidConfigurationException('vivace_messenger_insight.scheduler.enabled: true requires symfony/scheduler.');
            }
            $builder->setParameter('vivace_messenger_insight.scheduler.status', 'not_installed');

            return;
        }
        // without an active native scheduler SchedulerIntegrationPass removes the services, the diagnostics report "inactive"
        $builder->setParameter('vivace_messenger_insight.scheduler.status', 'available');
        /** @var array{timeouts: array{connect: int, read: int}} $journal */
        $journal = $config['journal'];
        /** @var array{enabled: bool, overrides: array<string, array{operation_timeout: ?float}>} $transports */
        $transports = $config['transports'];
        $p = 'vivace_messenger_insight.scheduler.';
        $journalStep = (float) ($journal['timeouts']['connect'] + $journal['timeouts']['read']);
        $builder->setParameter($p.'enabled', $scheduler['enabled']);
        $services = $container->services();
        $services->set($p.'run_ids', Scheduling\RunIds::class);
        $services->set($p.'delivery_phases', Scheduling\DeliveryPhases::class);
        $services->set($p.'receivers', Scheduling\SchedulerReceivers::class)
            ->args([abstract_arg('scheduler receivers (SchedulerIntegrationPass)'), service('messenger.receiver_locator')->nullOnInvalid()]);
        $services->set($p.'task_ids', Scheduling\TaskIdResolver::class)
            ->args([abstract_arg('schedule provider locator (SchedulerIntegrationPass)')]);
        $services->set($p.'tracking_listener', Scheduling\ScheduleTrackingListener::class)
            ->args([service($p.'receivers'), service($p.'run_ids'), service($p.'delivery_phases'), service($p.'task_ids')])
            ->tag('kernel.event_subscriber');
        // own breaker of the scheduler step (journal settings): the journal writes keep their own state
        $services->set($p.'pause_breaker', Journal\CircuitBreaker::class)
            ->args([param('vivace_messenger_insight.journal.breaker_enabled'), param('vivace_messenger_insight.journal.breaker_threshold'), param('vivace_messenger_insight.journal.breaker_cooldown')]);
        $services->set($p.'pause_store', Scheduling\PauseStore::class)
            ->args([service('vivace_messenger_insight.journal.connection'), $scheduler['pause']['cache_ttl'], 'deny' === $scheduler['pause']['initial_failure_strategy'], service('logger')->ignoreOnInvalid(), service($p.'pause_breaker')])
            ->tag('monolog.logger', ['channel' => 'messenger_insight']);
        $services->set($p.'pause_listener', Scheduling\SchedulePauseListener::class)
            ->args([service($p.'delivery_phases'), service($p.'pause_store')])
            ->tag('kernel.event_subscriber');
        $services->set($p.'inspector', Scheduling\ScheduleInspector::class)
            ->args([
                abstract_arg('schedule provider locator (SchedulerIntegrationPass)'),
                abstract_arg('schedule names (SchedulerIntegrationPass)'),
                service($p.'receivers'),
                service($p.'pause_store'),
                array_values(array_unique($scheduler['trigger']['excluded_tasks'])),
                $scheduler['history']['next_runs'],
            ]);
        $builder->setAlias(Scheduling\ScheduleInspector::class, $p.'inspector');
        $services->set($p.'history', Scheduling\ScheduleHistoryProvider::class)
            ->args([service('vivace_messenger_insight.journal.connection'), $scheduler['history']['list_limit']]);
        $builder->setAlias(Scheduling\ScheduleHistoryProvider::class, $p.'history');
        $services->set($p.'pause_manager', Scheduling\PauseManager::class)
            ->args([
                service($p.'pause_store'),
                service($p.'inspector'),
                service('vivace_messenger_insight.locks'),
                service('vivace_messenger_insight.audit_writer'),
                $journalStep,
                service('event_dispatcher')->ignoreOnInvalid(),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger_insight_audit']);
        $builder->setAlias(Scheduling\PauseManager::class, $p.'pause_manager');
        if ($transports['enabled']) {
            $timeouts = [];
            foreach ($transports['overrides'] as $name => $override) {
                if (null !== ($override['operation_timeout'] ?? null)) {
                    $timeouts[$name] = $override['operation_timeout'];
                }
            }
            // the trigger reuses the send safeguard of the administrative actions (sender guard, isolation and guard middleware)
            $services->set($p.'task_trigger', Scheduling\TaskTrigger::class)
                ->args([
                    '$inspector' => service($p.'inspector'),
                    '$locks' => service('vivace_messenger_insight.locks'),
                    '$audit' => service('vivace_messenger_insight.audit_writer'),
                    '$bus' => service('messenger.routable_message_bus'),
                    '$senders' => service('messenger.senders_locator'),
                    '$guard' => service('vivace_messenger_insight.sender_guard'),
                    '$classifier' => service('vivace_messenger_insight.sender_classifier'),
                    '$runIds' => service($p.'run_ids'),
                    '$guardedBuses' => abstract_arg('guarded buses (TransportRegistryPass)'),
                    '$defaultBus' => abstract_arg('default bus (TransportRegistryPass)'),
                    '$pauses' => service($p.'pause_store'),
                    '$enabled' => $scheduler['trigger']['enabled'],
                    '$maxMessages' => $scheduler['trigger']['max_messages'],
                    '$defaultTransport' => $scheduler['trigger']['default_transport'],
                    '$allowTransportOverride' => $scheduler['trigger']['allow_transport_override'],
                    '$allowedTransports' => array_values(array_unique($scheduler['trigger']['allowed_transports'])),
                    '$allowDynamicProviders' => $scheduler['trigger']['allow_dynamic_providers'],
                    '$operationTimeouts' => $timeouts,
                    '$journalStepBudget' => $journalStep,
                    '$dispatcher' => service('event_dispatcher')->ignoreOnInvalid(),
                    '$logger' => service('logger')->ignoreOnInvalid(),
                ])
                ->tag('monolog.logger', ['channel' => 'messenger_insight_audit']);
            $builder->setAlias(Scheduling\TaskTrigger::class, $p.'task_trigger');
        }
        $services->set($p.'diagnostics', Diagnostics\SchedulerDiagnostics::class)
            ->args([
                service($p.'inspector'),
                service($p.'pause_manager'),
                service($p.'pause_store'),
                service('vivace_messenger_insight.locks'),
                service($p.'task_trigger')->nullOnInvalid(),
                $scheduler['pause']['cache_ttl'],
                $scheduler['pause']['initial_failure_strategy'],
            ]);
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            $services->set($p.'command.list', Command\ScheduleListCommand::class)
                ->args([service($p.'inspector'), service($p.'history'), service($p.'task_trigger')->nullOnInvalid()])
                ->tag('console.command');
            $services->set($p.'command.pause', Command\SchedulePauseCommand::class)
                ->args([service($p.'pause_manager')])
                ->tag('console.command');
            $services->set($p.'command.resume', Command\ScheduleResumeCommand::class)
                ->args([service($p.'pause_manager')])
                ->tag('console.command');
            $services->set($p.'command.trigger', Command\ScheduleTriggerCommand::class)
                ->args([service($p.'task_trigger')->nullOnInvalid()])
                ->tag('console.command');
        }
    }

    /**
     * The audited exports of the journal and the audit (CSV, JSON and, with openspout/openspout, XLSX) and the CSV
     * export of the statistics.
     */
    private function loadExports(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $p = 'vivace_messenger_insight.';
        $services = $container->services();
        $services->set($p.'export.journal', Export\JournalExport::class)
            ->args([
                service($p.'read.executions'),
                service($p.'audit_writer'),
                service($p.'export.limits'),
                service($p.'read.audit'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger_insight_audit']);
        $builder->setAlias(Export\JournalExport::class, $p.'export.journal');
        $services->set($p.'export.statistics', Export\StatisticsExport::class);
        $builder->setAlias(Export\StatisticsExport::class, $p.'export.statistics');
    }

    /**
     * Retention and pruning, the exports and the three commands outside the scheduler integration
     * (messenger:insight, messenger:insight:doctor, messenger:insight:prune). Scheduler services are optional
     * references: without an active scheduler integration orphan cleanup is refused.
     *
     * @param array<string, mixed> $config
     */
    private function loadLifecycle(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $p = 'vivace_messenger_insight.';
        /** @var array{handled: string, retrying: string, failed: string, skipped: string, audit: string, keep_per_task: int, orphan_min_age: string} $retention */
        $retention = $config['retention'];
        /** @var array{batch_size: int, max_batch_size: int, max_runtime: int} $prune */
        $prune = $config['prune'];
        /** @var array{timeouts: array{connect: int, read: int}, entity_manager: string} $journal */
        $journal = $config['journal'];
        $seconds = static fn (string $value): int => Retention\Duration::seconds($value) ?? throw new InvalidConfigurationException('Invalid duration.');
        $builder->setParameter($p.'retention', [
            'handled' => $seconds($retention['handled']),
            'retrying' => $seconds($retention['retrying']),
            'failed' => $seconds($retention['failed']),
            'skipped' => $seconds($retention['skipped']),
            'audit' => $seconds($retention['audit']),
            'keep_per_task' => $retention['keep_per_task'],
            'orphan_min_age' => $seconds($retention['orphan_min_age']),
        ] + $prune);
        /** @var array{csv_limit: int, json_limit: int, xlsx_limit: int} $export */
        $export = $config['export'];
        $builder->setParameter($p.'export.limits', $export);
        $services = $container->services();
        $services->set($p.'journal_pruner', Retention\JournalPruner::class)
            ->args([
                service($p.'journal.connection'),
                service($p.'audit_writer'),
                service($p.'locks'),
                ['handled' => $seconds($retention['handled']), 'retrying' => $seconds($retention['retrying']), 'failed' => $seconds($retention['failed']), 'skipped' => $seconds($retention['skipped'])],
                $seconds($retention['audit']),
                $retention['keep_per_task'],
                $seconds($retention['orphan_min_age']),
                $prune['batch_size'],
                $prune['max_batch_size'],
                $prune['max_runtime'],
                service($p.'scheduler.inspector')->nullOnInvalid(),
                (float) ($journal['timeouts']['connect'] + $journal['timeouts']['read']),
                service('event_dispatcher')->ignoreOnInvalid(),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger_insight_audit']);
        $builder->setAlias(Retention\JournalPruner::class, $p.'journal_pruner');
        $services->set($p.'export.limits', Export\ExportLimits::class)
            ->factory([Export\ExportLimits::class, 'fromConfig'])
            ->args([$export]);
        // the writers of the exports implement the writer contract of vivace-project/exporter, which the backend
        // requires; without the package there is no export
        if (interface_exists(\Vivace\Exporter\Writer\TypedWriterInterface::class)) {
            $this->loadExports($container, $builder);
        }
        /** @var array{timezone: ?string} $admin */
        $admin = $config['admin'];
        $services->set($p.'read.live', Read\LiveData::class)
            ->args([
                service($p.'statistics.snapshots'),
                service($p.'statistics.snapshot_cache'),
                service($p.'read.executions'),
                service($p.'queue_inspector')->nullOnInvalid(),
                service($p.'worker_registry')->nullOnInvalid(),
                service($p.'scheduler.inspector')->nullOnInvalid(),
                $admin['timezone'] ?? date_default_timezone_get(),
            ]);
        /** @var array{async: bool, sync: bool} $tracking */
        $tracking = $config['tracking'];
        /** @var array{enabled: bool, cache_pool: string} $workers */
        $workers = $config['workers'];
        /** @var array{overrides: array<string, array{operation_timeout: ?float}>} $transports */
        $transports = $config['transports'];
        $services->set($p.'doctor', Diagnostics\Doctor::class)
            ->args([
                [
                    'enabled' => true,
                    'bundles' => '%kernel.bundles%',
                    'backend' => '%'.$p.'backend.status%',
                    'tracking' => ['async' => $tracking['async'], 'sync' => $tracking['sync']],
                    'retention' => ['handled' => $seconds($retention['handled']), 'retrying' => $seconds($retention['retrying']), 'failed' => $seconds($retention['failed']), 'skipped' => $seconds($retention['skipped']), 'audit' => $seconds($retention['audit']), 'keep_per_task' => $retention['keep_per_task'], 'orphan_min_age' => $seconds($retention['orphan_min_age'])],
                    'export' => $export,
                    'scheduler' => '%'.$p.'scheduler.status%',
                    'scheduler_routing' => '%'.$p.'scheduler.messenger_routing%',
                    'operation_timeouts' => array_map(static fn (array $o): ?float => $o['operation_timeout'] ?? null, $transports['overrides']),
                    'journal_step' => (float) ($journal['timeouts']['connect'] + $journal['timeouts']['read']),
                    'workers' => $workers['enabled'],
                    'type_names' => '%'.MessageTypeNamePass::PARAMETER.'%',
                ],
                service($p.'journal.connection'),
                service('doctrine.dbal.default_connection')->nullOnInvalid(),
                service('doctrine.orm.'.$journal['entity_manager'].'_entity_manager')->nullOnInvalid(),
                service($p.'integration_diagnostics')->nullOnInvalid(),
                service($p.'scheduler.diagnostics')->nullOnInvalid(),
                service($p.'locks'),
                service($p.'tracking.report_cache_pool')->nullOnInvalid(),
                service('cache.messenger_insight.snapshots')->nullOnInvalid(),
                service($workers['cache_pool'])->nullOnInvalid(),
                service($p.'transport_registry')->nullOnInvalid(),
            ]);
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            $services->set($p.'command.live', Command\InsightCommand::class)
                ->args([service($p.'read.live'), service($p.'statistics.snapshots')])
                ->tag('console.command');
            $services->set($p.'command.doctor', Command\DoctorCommand::class)
                ->args([service($p.'doctor')])
                ->tag('console.command');
            $services->set($p.'command.prune', Command\PruneCommand::class)
                ->args([service($p.'journal_pruner'), service($p.'scheduler.pause_manager')->nullOnInvalid(), '%'.$p.'retention%'])
                ->tag('console.command');
        }
    }

    /**
     * Runtime: worker registry and monitor, transport registry, queue inspection, audit and administrative
     * actions. With the kill switch none of them exists (no active runtime function, no mutation).
     *
     * @param array<string, mixed> $config
     */
    private function loadRuntime(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $p = 'vivace_messenger_insight.';
        /** @var array{enabled: bool, cache_pool: string, heartbeat_interval: int, update_interval: int, stale_after: int, stalled_after: int, idle_ttl: int, busy_ttl: int} $workers */
        $workers = $config['workers'];
        /** @var array{store: string, namespace: ?string, lease: float} $locking */
        $locking = $config['locking'];
        /** @var array{enabled: bool, count_cache_ttl: int, error_cache_ttl: int, list_limit: int, max_list_limit: int, allow_payload_view: bool, allow_remove: bool, retry_declared_async_transports: list<string>, retry: array{batch_limit: int}, remove: array{batch_limit: int}, batch_time_budget: int, failure_lookup_limit: int, alias_groups: list<list<string>>, overrides: array<string, array{allow_remove: ?bool, operation_timeout: ?float}>} $transports */
        $transports = $config['transports'];
        /** @var array{timeouts: array{connect: int, read: int}, entity_manager: string} $journal */
        $journal = $config['journal'];
        $services = $container->services();
        $services->set($p.'locks', Locking\InsightLocks::class)
            ->args([
                service('lock.'.$locking['store'].'.factory')->nullOnInvalid(),
                $locking['namespace'] ?? '%kernel.container_class%',
                $locking['lease'],
            ]);
        // statistics snapshots with coordinated recomputation through the Insight lock store
        $services->set($p.'statistics.snapshot_cache', Statistics\SnapshotCache::class)
            ->args([service('cache.messenger_insight.snapshots'), service($p.'locks'), '%kernel.project_dir%|%kernel.environment%', service('logger')->ignoreOnInvalid()]);
        $services->set($p.'statistics.snapshots', Statistics\StatisticsSnapshots::class)
            ->args([service($p.'statistics.provider'), service($p.'statistics.snapshot_cache')]);
        $builder->setAlias(Statistics\StatisticsSnapshots::class, $p.'statistics.snapshots');
        // workers.enabled: false switches off the whole worker integration: no monitor and no registry, so the backend
        // has no worker entry, page or live area instead of an always empty list
        if ($workers['enabled']) {
            $services->set($p.'worker_registry', Worker\WorkerRegistry::class)
                ->args([
                    service($workers['cache_pool'])->nullOnInvalid(),
                    service($p.'locks'),
                    $workers['stale_after'],
                    $workers['stalled_after'],
                ]);
            $builder->setAlias(Worker\WorkerRegistry::class, $p.'worker_registry');
            $services->set($p.'worker_monitor', Worker\WorkerMonitor::class)
                ->args([
                    service($p.'worker_registry'),
                    service($p.'worker_identity'),
                    service($p.'journal.recorder'),
                    '%vivace_messenger_insight.application_version%',
                    $workers['heartbeat_interval'],
                    $workers['update_interval'],
                    $workers['idle_ttl'],
                    $workers['busy_ttl'],
                    service('logger')->ignoreOnInvalid(),
                ])
                ->tag('kernel.event_subscriber')
                ->tag('monolog.logger', ['channel' => 'messenger_insight']);
        }
        // audit of every administrative action (transport actions and scheduler actions)
        $services->set($p.'audit_writer', Audit\AuditWriter::class)
            ->args([service($p.'journal.connection')]);
        $services->set($p.'audit_repository', Audit\AuditRepository::class)
            ->args([service('doctrine.orm.'.$journal['entity_manager'].'_entity_manager')]);
        $builder->setAlias(Audit\AuditRepository::class, $p.'audit_repository');
        // audit-first deletion of journal executions (backend and direct callers)
        $services->set($p.'execution_deletion', Action\ExecutionDeletion::class)
            ->args([service($p.'journal.connection'), service($p.'audit_writer'), service('event_dispatcher')->ignoreOnInvalid(), service('logger')->ignoreOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'messenger_insight_audit']);
        $builder->setAlias(Action\ExecutionDeletion::class, $p.'execution_deletion');
        $builder->setParameter($p.'transports.allow_payload_view', $transports['allow_payload_view']);
        if (!$transports['enabled']) {
            return;
        }
        $removeOptIns = [];
        $timeouts = [];
        foreach ($transports['overrides'] as $name => $override) {
            if (null !== ($override['allow_remove'] ?? null)) {
                $removeOptIns[$name] = $override['allow_remove'];
            }
            if (null !== ($override['operation_timeout'] ?? null)) {
                $timeouts[$name] = $override['operation_timeout'];
            }
        }
        $builder->setParameter($p.'transports.alias_groups', array_values(array_map(static fn (array $group): array => array_values(array_unique($group)), $transports['alias_groups'])));
        $builder->setParameter($p.'transports.remove_opt_ins', $removeOptIns);
        $builder->setParameter($p.'transports.allow_remove', $transports['allow_remove']);
        $builder->setParameter($p.'transports.operation_timeouts', $timeouts);
        $builder->setParameter($p.'transports.retry_declared_async', array_values(array_unique($transports['retry_declared_async_transports'])));
        $services->set($p.'transport_registry', Transport\TransportRegistry::class)
            ->args([
                abstract_arg('transport locator (TransportRegistryPass)'),
                abstract_arg('transport names'),
                abstract_arg('failure transport names'),
                abstract_arg('failure map'),
                abstract_arg('failure map known'),
                abstract_arg('outboxes'),
                $transports['allow_remove'],
                $removeOptIns,
                '%'.$p.'transports.alias_groups%',
                $transports['allow_payload_view'],
            ]);
        $services->set($p.'queue_inspector', Transport\QueueInspector::class)
            ->args([
                service($p.'transport_registry'),
                service($p.'capture'),
                service($p.'redaction'),
                service('messenger.failed_message_repository')->nullOnInvalid(),
                service('cache.messenger_insight.transports')->nullOnInvalid(),
                $transports['count_cache_ttl'],
                $transports['error_cache_ttl'],
                $transports['list_limit'],
                $transports['max_list_limit'],
                $transports['failure_lookup_limit'],
            ]);
        $builder->setAlias(Transport\QueueInspector::class, $p.'queue_inspector');
        $services->set($p.'sender_classifier', Action\SenderClassifier::class)
            ->args(['%'.$p.'transports.retry_declared_async%']);
        $services->set($p.'sender_guard', Action\SenderGuard::class)
            ->args([service($p.'sender_classifier')])
            ->tag('kernel.event_subscriber')
            ->tag('kernel.reset', ['method' => 'reset']);
        // directly inside the native dispatch_on_failure: a failing action dispatch never triggers the application's
        // failure message in the administrative process
        $services->set($p.'action_failure_isolation_middleware', Action\ActionFailureIsolationMiddleware::class)
            ->args([service($p.'sender_guard')])
            ->tag('messenger.middleware', ['bus' => '*', 'after' => 'dispatch_on_failure', 'before' => ['dispatch_after_current_bus', 'failed_message_processing_middleware', 'send_message']]);
        // directly after send_message: reached only without a selected sender
        $services->set($p.'action_guard_middleware', Action\ActionGuardMiddleware::class)
            ->args([service($p.'sender_guard')])
            ->tag('messenger.middleware', ['bus' => '*', 'after' => 'send_message', 'before' => ['inbox', 'chain', 'handle_message']]);
        $services->set($p.'message_actions', Action\MessageActions::class)
            ->args([
                service($p.'transport_registry'),
                service($p.'locks'),
                service($p.'audit_writer'),
                service('messenger.routable_message_bus'),
                service('messenger.senders_locator'),
                service($p.'sender_guard'),
                service($p.'sender_classifier'),
                abstract_arg('guarded buses (TransportRegistryPass)'),
                abstract_arg('default bus (TransportRegistryPass)'),
                service('messenger.failed_message_repository')->nullOnInvalid(),
                service('event_dispatcher')->ignoreOnInvalid(),
                $timeouts,
                (float) ($journal['timeouts']['connect'] + $journal['timeouts']['read']),
                $transports['retry']['batch_limit'],
                $transports['remove']['batch_limit'],
                (float) $transports['batch_time_budget'],
                service('logger')->ignoreOnInvalid(),
                service($p.'scheduler.run_ids')->nullOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger_insight_audit']);
        $builder->setAlias(Action\MessageActions::class, $p.'message_actions');
    }
}
