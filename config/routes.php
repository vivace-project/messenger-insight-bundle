<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Controller pages, fragments and actions of the backend, loaded by the route loader of the type
 * "vivace_messenger_insight" only while the backend is active. The application imports it under its Vivace admin
 * prefix, e.g. config/routes/vivace_messenger_insight.php:
 *
 *     $routes->import('.', 'vivace_messenger_insight')->prefix('/admin');
 *
 * The two admins (executions, audit) come with the routes of the Vivace admin. Changing actions are POST only.
 */
return static function (RoutingConfigurator $routes): void {
    $page = 'vivace_messenger_insight.backend.controller.pages';
    $action = 'vivace_messenger_insight.backend.controller.actions';
    $prefix = 'vivace_messenger_insight_';
    $name = ['name' => '[^/]{1,255}'];
    $id = ['id' => '[^/]{1,255}'];
    $section = ['section' => 'kpis|throughput|workers|transports|failures|latest|schedules'];

    $routes->add($prefix.'dashboard', '/messenger-insight')->controller([$page, 'dashboard'])->methods(['GET']);
    $routes->add($prefix.'fragment', '/messenger-insight/fragment/{section}')->controller([$page, 'fragment'])->requirements($section)->methods(['GET']);
    $routes->add($prefix.'transports', '/messenger-insight/transports')->controller([$page, 'transports'])->methods(['GET']);
    $routes->add($prefix.'transport', '/messenger-insight/transports/{name}')->controller([$page, 'transport'])->requirements($name)->methods(['GET']);
    $routes->add($prefix.'message', '/messenger-insight/transports/{name}/messages/{id}')->controller([$page, 'message'])->requirements($name + $id)->methods(['GET']);
    $routes->add($prefix.'workers', '/messenger-insight/workers')->controller([$page, 'workers'])->methods(['GET']);
    $routes->add($prefix.'schedules', '/messenger-insight/schedules')->controller([$page, 'schedules'])->methods(['GET']);
    $routes->add($prefix.'statistics', '/messenger-insight/statistics')->controller([$page, 'statistics'])->methods(['GET']);
    $routes->add($prefix.'statistics_export', '/messenger-insight/statistics/export.csv')->controller([$page, 'statisticsExport'])->methods(['GET']);

    $routes->add($prefix.'message_action', '/messenger-insight/transports/{name}/action')->controller([$action, 'message'])->requirements($name)->methods(['POST']);
    $routes->add($prefix.'schedule_action', '/messenger-insight/schedules/action')->controller([$action, 'schedule'])->methods(['POST']);
};
