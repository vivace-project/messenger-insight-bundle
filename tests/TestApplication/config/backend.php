<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Vivace\MessengerInsightBundle\Backend\Security\InsightRoles;

/*
 * The backend of the test application (kernel option "backend"). The application keeps the Vivace admin's
 * default no-op security handler on purpose: the Insight admins protect themselves with their own role handler.
 * One in-memory user per role set; the collective role comes from the bundle's prepend of the role hierarchy.
 */
return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'default_locale' => 'de',
        'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
        'csrf_protection' => true,
        'translator' => ['fallbacks' => ['en']],
        'assets' => true,
        'form' => true,
        'validation' => true,
    ]);
    $container->extension('twig', ['strict_variables' => true]);
    $users = [
        'none' => ['ROLE_USER'],
        'viewer' => [InsightRoles::VIEW],
        'lister' => [InsightRoles::VIEW, InsightRoles::EXECUTION_LIST],
        'reader' => [InsightRoles::VIEW, InsightRoles::EXECUTION_LIST, InsightRoles::EXECUTION_VIEW],
        'payload' => [InsightRoles::VIEW, InsightRoles::EXECUTION_LIST, InsightRoles::EXECUTION_VIEW, InsightRoles::PAYLOAD],
        'deleter' => [InsightRoles::VIEW, InsightRoles::EXECUTION_LIST, InsightRoles::EXECUTION_VIEW, InsightRoles::EXECUTION_DELETE],
        'operator' => [InsightRoles::VIEW, InsightRoles::RETRY, InsightRoles::REMOVE, InsightRoles::PAUSE, InsightRoles::TRIGGER],
        'auditor' => [InsightRoles::AUDIT_LIST, InsightRoles::AUDIT_VIEW],
        'admin' => [InsightRoles::ADMIN],
        'exporter' => [InsightRoles::VIEW, InsightRoles::EXECUTION_LIST, InsightRoles::EXECUTION_VIEW, InsightRoles::PAYLOAD, InsightRoles::EXECUTION_EXPORT],
        'auditexp' => [InsightRoles::AUDIT_LIST, InsightRoles::AUDIT_EXPORT],
        'vivace' => ['ROLE_VIVACE_ADMIN', 'ROLE_SUPER_ADMIN'],
    ];
    $container->extension('security', [
        'password_hashers' => [Symfony\Component\Security\Core\User\InMemoryUser::class => 'plaintext'],
        'providers' => ['users' => ['memory' => ['users' => array_map(static fn (array $roles): array => ['password' => 'test', 'roles' => $roles], $users)]]],
        'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users', 'http_basic' => null]],
        'access_control' => [['path' => '^/admin', 'roles' => 'IS_AUTHENTICATED_FULLY']],
    ]);
    $container->extension('vivace_admin', [
        'title' => 'Messenger Insight Test',
        'security' => ['handler' => 'vivace.admin.security.handler.noop'],
        'dashboard' => ['blocks' => [
            ['type' => 'vivace_messenger_insight.block.kpi', 'position' => 'top', 'class' => 'col-12'],
            ['type' => 'vivace_messenger_insight.block.workers', 'position' => 'left', 'class' => 'col-md-6'],
            ['type' => 'vivace_messenger_insight.block.queues', 'position' => 'right', 'class' => 'col-md-6'],
            ['type' => 'vivace_messenger_insight.block.failures', 'position' => 'bottom', 'class' => 'col-12'],
        ]],
    ]);
    $container->extension('vivace_block', []);
};
