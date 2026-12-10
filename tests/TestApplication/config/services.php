<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AfterHandlersMiddleware;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AppMiddleware;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\FailingMiddleware;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MaskingRedactor;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MemoryLogger;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('Vivace\\MessengerInsightBundle\\Tests\\TestApplication\\', '../')
        ->exclude(['../Kernel.php', '../config/', '../bin/', '../Message/', '../Scheduler/', '../Transport/RecordingTransport.php', '../Service/DynamicSendersLocator.php', '../Service/ControllableLockStore.php', '../Service/AuditFaultConnection.php']);
    // test schedules only with the scheduler package (an installation without it still boots)
    if (class_exists(Symfony\Component\Scheduler\Schedule::class)) {
        $services->load('Vivace\\MessengerInsightBundle\\Tests\\TestApplication\\Scheduler\\', '../Scheduler/')
            ->exclude(['../Scheduler/SchedulerProbe.php', '../Scheduler/NaivePauseListener.php']);
    }
    $services->set('logger', MemoryLogger::class)->args([param('mi_test.state_dir')])->public();
    // the snapshot probe uses the bundle's (private) snapshot cache; with the kill switch there is none
    $services->set(Vivace\MessengerInsightBundle\Tests\TestApplication\Command\SnapshotProbeCommand::class)
        ->args([service('vivace_messenger_insight.statistics.snapshot_cache')->nullOnInvalid(), param('mi_test.state_dir')]);
    $services->set(MaskingRedactor::class)->public();
    $services->alias(DataRedactorInterface::class, MaskingRedactor::class);
    $services->set('mi_test.after_handlers_middleware', AfterHandlersMiddleware::class)->args([param('mi_test.state_dir')]);
    $services->set('mi_test.app_middleware', AppMiddleware::class);
    $services->set(FailingMiddleware::class)->public();
    $services->alias('mi_test.bus.default', 'messenger.bus.default')->public();
    $services->alias('mi_test.bus.other', 'messenger.bus.other')->public();
    $services->alias('mi_test.doctrine', 'doctrine')->public();
    // the Redis and AMQP bridges are dev dependencies of this package; the native MessengerBundle registers their
    // factories only for non-dev installations (ContainerBuilder::willBeAvailable), so the test application does it
    if (class_exists(Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransportFactory::class)) {
        $services->set('mi_test.redis_transport_factory', Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransportFactory::class)->tag('messenger.transport_factory');
    }
    if (class_exists(Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransportFactory::class)) {
        $services->set('mi_test.amqp_transport_factory', Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransportFactory::class)->tag('messenger.transport_factory');
    }
    // unknown application serializers
    $services->set('mi_test.serializer.opaque', Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ForeignSerializers::class)->args(['opaque']);
    $services->set('mi_test.serializer.discarding', Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ForeignSerializers::class)->args(['discarding']);
    $services->set('mi_test.serializer.selective', Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ForeignSerializers::class)
        ->args(['selective', [Vivace\MessengerInsightBundle\Stamp\LabelStamp::class, Vivace\MessengerInsightBundle\Stamp\TraceStamp::class, Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp::class]]);
    $services->set('mi_test.serializer.delegating', Vivace\MessengerInsightBundle\Tests\TestApplication\Service\DecoratingSerializer::class)
        ->args([service('messenger.transport.native_php_serializer')]);
    // an application-defined InteropSerializer with a PHP body and the native default mapper list
    $services->set('mi_test.interop_php_serializer', Symfony\Component\Messenger\Transport\Serialization\InteropSerializer::class)
        ->args([service('messenger.transport.native_php_serializer')]);
};
