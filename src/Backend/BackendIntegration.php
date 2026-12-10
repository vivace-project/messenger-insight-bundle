<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Vivace\MessengerInsightBundle\Audit\AuditEntry;
use Vivace\MessengerInsightBundle\Backend\Security\InsightRoles;
use Vivace\MessengerInsightBundle\Journal\Execution;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The backend in the Vivace admin: two native admins (executions, audit), five controller pages in the layout of the
 * admin, four blocks,
 * fragments and two Stimulus controllers (refresh, copy) on the theme's Stimulus application. Active only with admin.enabled, without
 * the kill switch, and when VivaceAdminBundle, TwigBundle and SecurityBundle are registered; otherwise no backend
 * service exists.
 *
 * @internal
 */
final class BackendIntegration
{
    public const string ROUTE_PREFIX = 'vivace_messenger_insight_';
    public const string SCRIPT = 'bundles/vivacemessengerinsight/js/messenger-insight.js';
    private const string P = 'vivace_messenger_insight.backend.';

    /**
     * @param array<string, mixed> $admin raw admin configuration (prepends run before the tree is processed)
     */
    public static function prepend(ContainerBuilder $builder, bool $enabled, array $admin): void
    {
        // the same bundles as load(): no menu entry that points to a route or admin that does not exist
        if (!$enabled || false === ($admin['enabled'] ?? true) || !self::bundles($builder, ['VivaceAdminBundle', 'TwigBundle', 'SecurityBundle'])) {
            return;
        }
        $label = \is_string($admin['menu_group'] ?? null) && '' !== $admin['menu_group'] ? $admin['menu_group'] : 'Messenger';
        $route = static fn (string $name, string $label, string $icon): array => ['route' => self::ROUTE_PREFIX.$name, 'label' => $label, 'icon' => '<i class="fas '.$icon.'"></i>', 'roles' => [InsightRoles::VIEW]];
        $builder->prependExtensionConfig('vivace_admin', [
            'dashboard' => ['groups' => ['messenger_insight' => [
                'label' => $label,
                'translation_domain' => 'VivaceMessengerInsightBundle',
                'icon' => '<i class="fas fa-envelope-open-text"></i>',
                'items' => [
                    $route('dashboard', 'menu.dashboard', 'fa-gauge-high'),
                    ['admin' => InsightRoles::EXECUTION_ADMIN_CODE, 'icon' => '<i class="fas fa-list-check"></i>'],
                    $route('transports', 'menu.transports', 'fa-right-left'),
                    $route('workers', 'menu.workers', 'fa-gears'),
                    $route('schedules', 'menu.schedules', 'fa-calendar-days'),
                    $route('statistics', 'menu.statistics', 'fa-chart-column'),
                    ['admin' => InsightRoles::AUDIT_ADMIN_CODE, 'icon' => '<i class="fas fa-clipboard-list"></i>'],
                ],
            ]]],
            // our Stimulus controller registers itself on the theme's application, loaded after the theme's script
            'assets' => ['extra_javascripts' => [self::SCRIPT]],
        ]);
        if (false !== ($admin['role_hierarchy'] ?? true) && self::bundles($builder, ['SecurityBundle'])) {
            $builder->prependExtensionConfig('security', ['role_hierarchy' => [InsightRoles::ADMIN => InsightRoles::all()]]);
        }
    }

    /**
     * @param array{enabled: bool, menu_group: string, role_hierarchy: bool, timezone: ?string} $admin
     */
    public static function load(array $admin, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $active = $admin['enabled'] && self::bundles($builder, ['VivaceAdminBundle', 'TwigBundle', 'SecurityBundle']);
        $builder->setParameter(self::P.'status', $active ? 'active' : ($admin['enabled'] ? 'missing_bundles' : 'disabled'));
        $builder->setParameter(self::P.'active', $active);
        if (!$active) {
            return;
        }
        $builder->setParameter(self::P.'timezone', $admin['timezone'] ?? date_default_timezone_get());
        $p = 'vivace_messenger_insight.';
        $services = $container->services();
        $services->set(self::P.'permissions', Security\Permissions::class)
            ->args([service('security.authorization_checker'), service('security.token_storage'), param($p.'transports.allow_payload_view')]);
        // the admins check their roles with a handler of their own, independent of the application's global
        // vivace_admin.security.handler
        $services->set(self::P.'security_handler', Security\InsightSecurityHandler::class)
            ->args([service('security.authorization_checker')]);

        $adminTag = static fn (string $class, string $model, string $code, string $label, string $controller, string $icon): \Symfony\Component\DependencyInjection\Loader\Configurator\ServiceConfigurator => $services->set(self::P.'admin.'.$label, $class)
            ->tag('vivace.admin', [
                'model_class' => $model,
                'manager_type' => 'orm',
                'code' => $code,
                'controller' => $controller,
                'label' => 'menu.'.$label,
                'translation_domain' => 'VivaceMessengerInsightBundle',
                'label_translator_strategy' => 'vivace.admin.label.strategy.underscore',
                'security_handler' => self::P.'security_handler',
                'pager_type' => 'simple',
                'global_search' => false,
                'show_in_dashboard' => false,
                'show_mosaic_button' => false, // the keyset lists have no mosaic view
                'item_icon' => 'fas '.$icon,
            ])
            // only the documented roles: no grouping of the application's vivace_admin.security.information
            ->call('setSecurityInformation', [[]]);
        $adminTag(Admin\ExecutionAdmin::class, Execution::class, InsightRoles::EXECUTION_ADMIN_CODE, 'executions', self::P.'controller.execution_admin', 'fa-list-check');
        $adminTag(Admin\AuditAdmin::class, AuditEntry::class, InsightRoles::AUDIT_ADMIN_CODE, 'audit', self::P.'controller.audit_admin', 'fa-clipboard-list');

        $services->set($p.'read.filter_options', \Vivace\MessengerInsightBundle\Read\FilterOptions::class)
            ->args([service($p.'journal.connection'), service($p.'statistics.snapshot_cache')]);
        $services->alias(self::P.'live', $p.'read.live'); // the shared live read model (also messenger:insight)

        $controller = static fn (string $id, string $class): \Symfony\Component\DependencyInjection\Loader\Configurator\ServiceConfigurator => $services->set(self::P.'controller.'.$id, $class)
            ->public()
            ->autowire()
            ->tag('controller.service_arguments')
            ->tag('container.service_subscriber');
        $controller('execution_admin', Admin\ExecutionAdminController::class)
            ->arg('$executions', service($p.'read.executions'))
            ->arg('$options', service($p.'read.filter_options'))
            ->arg('$deletion', service($p.'execution_deletion'))
            ->arg('$flows', service($p.'flow_resolver')->nullOnInvalid())
            ->arg('$queues', service($p.'queue_inspector')->nullOnInvalid())
            ->arg('$permissions', service(self::P.'permissions'))
            ->arg('$timezone', param(self::P.'timezone'))
            ->arg('$exports', service($p.'export.journal'));
        $controller('audit_admin', Admin\AuditAdminController::class)
            ->arg('$audit', service($p.'read.audit'))
            ->arg('$timezone', param(self::P.'timezone'))
            ->arg('$live', service(self::P.'live'))
            ->arg('$exports', service($p.'export.journal'))
            ->arg('$permissions', service(self::P.'permissions'));
        $controller('pages', Controller\PageController::class)
            ->arg('$permissions', service(self::P.'permissions'))
            ->arg('$options', service($p.'read.filter_options'))
            ->arg('$live', service(self::P.'live'))
            ->arg('$statistics', service($p.'statistics.snapshots'))
            ->arg('$queues', service($p.'queue_inspector')->nullOnInvalid())
            ->arg('$messages', service($p.'message_actions')->nullOnInvalid())
            ->arg('$schedules', service($p.'scheduler.inspector')->nullOnInvalid())
            ->arg('$history', service($p.'scheduler.history')->nullOnInvalid())
            ->arg('$pauses', service($p.'scheduler.pause_manager')->nullOnInvalid())
            ->arg('$trigger', service($p.'scheduler.task_trigger')->nullOnInvalid())
            ->arg('$statisticsCsv', service($p.'export.statistics'));
        $controller('actions', Controller\ActionController::class)
            ->arg('$permissions', service(self::P.'permissions'))
            ->arg('$queues', service($p.'queue_inspector')->nullOnInvalid())
            ->arg('$messages', service($p.'message_actions')->nullOnInvalid())
            ->arg('$pauses', service($p.'scheduler.pause_manager')->nullOnInvalid())
            ->arg('$trigger', service($p.'scheduler.task_trigger')->nullOnInvalid())
            ->arg('$schedules', service($p.'scheduler.inspector')->nullOnInvalid())
            ->arg('$timezone', param(self::P.'timezone'));

        $services->set(self::P.'twig', Twig\InsightExtension::class)
            ->args([param(self::P.'timezone'), service('translator')->nullOnInvalid()])
            ->tag('twig.extension');
        $services->set(self::P.'menu', Menu\MenuListener::class)
            ->args([service($p.'queue_inspector')->nullOnInvalid(), service($p.'worker_registry')->nullOnInvalid(), service($p.'scheduler.inspector')->nullOnInvalid()])
            ->tag('kernel.event_subscriber');
        foreach (['kpi' => Block\KpiBlock::class, 'workers' => Block\WorkersBlock::class, 'queues' => Block\QueuesBlock::class, 'failures' => Block\FailuresBlock::class] as $name => $class) {
            $services->set($p.'block.'.$name, $class)
                ->args([service('twig'), service(self::P.'permissions'), service(self::P.'live')])
                ->tag('vivace.block');
        }
    }

    /**
     * @param list<string> $names
     */
    private static function bundles(ContainerBuilder $builder, array $names): bool
    {
        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];

        return \is_array($bundles) && array_all($names, static fn (string $name): bool => isset($bundles[$name]));
    }
}
