<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Vivace\MessengerInsightBundle\DependencyInjection\MessageTypeNamePass;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\UnregisteredTypedMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\TypedMessage\RegisteredTypedMessage;

/**
 * The compile-time check of the serialized type names: explicitly routed and handled message classes with a
 * serialized type name against the type map of the native serializer and the serializer of their transports. Only a
 * route to a transport that decodes with the Symfony serializer is a failure; the PHP serializer decodes by class name;
 * an unknown serializer and a class that is only handled are uncertain; wildcard routes and classes without a type
 * name are not counted; without the Symfony serializer nothing applies; an unknown structure is "unavailable".
 *
 * Proves [test-plan/TM-93]
 */
final class MessageTypeNamePassTest extends TestCase
{
    private const array SERIALIZERS = ['json' => Serializer::class, 'php' => PhpSerializer::class, 'interop' => InteropSerializer::class, 'own' => 'App\\Serializer\\OwnSerializer'];

    public function testOnlyARouteThroughTheSymfonySerializerFails(): void
    {
        $container = $this->container(['mi_test.typed_registered' => RegisteredTypedMessage::class]);
        $container->register('messenger.senders_locator')->setArguments([[RegisteredTypedMessage::class => ['json'], UnregisteredTypedMessage::class => ['php', 'interop'], '*' => ['json'], 'App\\*' => ['json'], PolicyMessage::class => ['json']]]);

        self::assertSame(['status' => 'checked', 'checked' => 2, 'unregistered' => [UnregisteredTypedMessage::class], 'uncertain' => []], $this->typeNames($container));
    }

    public function testTheClassNameDecodingOfThePhpSerializerIsNoFinding(): void
    {
        $container = $this->container([]);
        $container->register('messenger.senders_locator')->setArguments([[UnregisteredTypedMessage::class => ['php']]]);

        self::assertSame(['status' => 'checked', 'checked' => 1, 'unregistered' => [], 'uncertain' => []], $this->typeNames($container));
    }

    public function testAnUnknownSerializerOrAHandledOnlyClassIsUncertain(): void
    {
        $container = $this->container([]);
        $container->register('messenger.senders_locator')->setArguments([[UnregisteredTypedMessage::class => ['own']]]);
        self::assertSame(['status' => 'checked', 'checked' => 1, 'unregistered' => [], 'uncertain' => [UnregisteredTypedMessage::class]], $this->typeNames($container), 'an application serializer of unknown behavior');

        $container = $this->container([]);
        $container->register('messenger.bus.default.messenger.handlers_locator', HandlersLocator::class)->setArguments([[UnregisteredTypedMessage::class => []]]);
        self::assertSame(['status' => 'checked', 'checked' => 1, 'unregistered' => [], 'uncertain' => [UnregisteredTypedMessage::class]], $this->typeNames($container), 'only handled while a transport decodes with the Symfony serializer');

        $container = $this->container([], ['php' => PhpSerializer::class]);
        $container->register('messenger.bus.default.messenger.handlers_locator', HandlersLocator::class)->setArguments([[UnregisteredTypedMessage::class => []]]);
        self::assertSame(['status' => 'checked', 'checked' => 1, 'unregistered' => [], 'uncertain' => []], $this->typeNames($container), 'no transport decodes type names');
    }

    public function testATypeNameMappedToAnotherClassIsNotRegistered(): void
    {
        $container = $this->container(['mi_test.typed_registered' => PolicyMessage::class]);
        $container->register('messenger.senders_locator')->setArguments([[RegisteredTypedMessage::class => ['json']]]);

        self::assertSame(['status' => 'checked', 'checked' => 1, 'unregistered' => [RegisteredTypedMessage::class], 'uncertain' => []], $this->typeNames($container));
    }

    public function testWithoutAnyTypedClassNothingIsChecked(): void
    {
        $container = $this->container([]);
        $container->register('messenger.senders_locator')->setArguments([[PolicyMessage::class => ['json']]]);

        self::assertSame(['status' => 'checked', 'checked' => 0, 'unregistered' => [], 'uncertain' => []], $this->typeNames($container));
    }

    public function testWithoutTheSymfonySerializerNothingApplies(): void
    {
        self::assertSame(['status' => 'not_applicable', 'checked' => 0, 'unregistered' => [], 'uncertain' => []], $this->typeNames(new ContainerBuilder()));
    }

    public function testAnUnknownNativeStructureMakesNoStatement(): void
    {
        $unavailable = ['status' => 'unavailable', 'checked' => 0, 'unregistered' => [], 'uncertain' => []];

        $container = new ContainerBuilder();
        $container->setParameter('vivace_messenger_insight.transports.serializers', self::SERIALIZERS);
        $container->register('messenger.transport.symfony_serializer', Serializer::class)->setArguments([null, 'json', [], new Reference('some_map')]);
        self::assertSame($unavailable, $this->typeNames($container), 'a type map that is no array');

        $container = $this->container([]);
        $container->getParameterBag()->remove('vivace_messenger_insight.transports.serializers');
        self::assertSame($unavailable, $this->typeNames($container), 'no serializers of the transports');

        $container = $this->container([]);
        $container->register('messenger.senders_locator')->setArguments([new Reference('some_routing')]);
        self::assertSame($unavailable, $this->typeNames($container), 'a routing that is no array');

        $container = $this->container([]);
        $container->register('messenger.bus.default.messenger.handlers_locator', HandlersLocator::class)->setArguments([new Reference('some_handlers')]);
        self::assertSame($unavailable, $this->typeNames($container), 'handlers that are no array');
    }

    /**
     * @param array<string, class-string> $typeToClassMap
     * @param array<string, ?string>      $serializers
     */
    private function container(array $typeToClassMap, array $serializers = self::SERIALIZERS): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition('messenger.transport.symfony_serializer', new Definition(Serializer::class, [null, 'json', [], $typeToClassMap]));
        $container->setParameter('vivace_messenger_insight.transports.serializers', $serializers);

        return $container;
    }

    private function typeNames(ContainerBuilder $container): mixed
    {
        (new MessageTypeNamePass())->process($container);

        return $container->getParameter(MessageTypeNamePass::PARAMETER);
    }
}
