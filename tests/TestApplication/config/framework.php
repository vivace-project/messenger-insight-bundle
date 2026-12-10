<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret' => 'test-only-not-a-secret',
        'test' => true,
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'php_errors' => ['log' => true],
        'cache' => ['app' => 'cache.adapter.filesystem', 'pools' => ['cache.mi_test_scheduler' => ['adapter' => 'cache.app']]],
        'lock' => 'flock',
        'messenger' => [
            'failure_transport' => 'failed',
            'default_bus' => 'messenger.bus.default',
            'buses' => [
                'messenger.bus.default' => ['middleware' => ['doctrine_transaction', 'mi_test.after_handlers_middleware', Vivace\MessengerInsightBundle\Tests\TestApplication\Service\FailingMiddleware::class]],
                'messenger.bus.other' => ['middleware' => ['mi_test.app_middleware']],
            ],
            'transports' => [
                'async' => ['dsn' => 'doctrine://default?queue_name=async&auto_setup=true', 'retry_strategy' => ['max_retries' => 2, 'delay' => 0, 'multiplier' => 1, 'jitter' => 0]],
                'async_b' => ['dsn' => 'doctrine://default?queue_name=async_b&auto_setup=true', 'retry_strategy' => ['max_retries' => 0]],
                'failed' => ['dsn' => 'doctrine://default?queue_name=failed&auto_setup=true'],
                'bench' => ['dsn' => 'in-memory://?serialize=true', 'retry_strategy' => ['max_retries' => 0]],
                'sync' => ['dsn' => 'sync://?retry=true', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
            ],
            'routing' => [
                Message\AsyncMessage::class => 'async',
                Message\ProbeMessage::class => 'async',
                Message\NoHandlerMessage::class => 'async',
                Message\MultiHandlerMessage::class => 'async',
                Message\CaptureMessage::class => 'async',
                Message\FanOutMessage::class => ['async', 'async_b'],
                Message\SyncTransportMessage::class => 'sync',
                Message\UntrackedAsyncMessage::class => 'async',
                Message\BenchMessage::class => 'bench',
                Message\ScheduledMessage::class => 'async',
            ],
        ],
    ]);
    if (class_exists(Symfony\Component\Scheduler\SchedulerBundle::class)) {
        // scheduled messages are processed in the scheduler worker unless a task names transports
        $container->extension('scheduler', ['use_messenger_routing' => false]);
    }
    // the doctrine configuration is set by the test kernel (single connection or two business
    // connections with two entity managers and a dedicated journal connection)
    $container->extension('doctrine_migrations', [
        'migrations_paths' => ['MiTestMigrations' => '%mi_test.state_dir%/migrations'],
    ]);
};
