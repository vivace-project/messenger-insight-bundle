<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;

/**
 * Native registration of serialized type names for the doctor. A message class with #[AsMessage(serializedTypeName)]
 * is encoded under that name by the Symfony serializer, but the native MessengerPass maps the name back to the class
 * only for classes the container loaded as a resource (tag messenger.message). Such a message can be sent, but not
 * decoded again [tech-decisions/TD-084]. The PHP serializer decodes by class name and is not affected.
 *
 * Runs after the native MessengerPass and reads its results defensively: the explicitly routed classes (senders
 * locator), the handled classes (handlers locator of every bus), the type map of the native serializer and the
 * application serializer of every transport (StampPolicyPass). Wildcard, interface and parent routes are not
 * enumerated. An unregistered class is "unregistered" when it is routed to a transport that decodes with the Symfony
 * serializer, "uncertain" when the serializer of its transport is unknown or when it is only handled while some
 * transport decodes with the Symfony serializer; an unknown structure makes the result "unavailable" (no statement).
 *
 * @internal
 */
final class MessageTypeNamePass implements CompilerPassInterface
{
    public const string PARAMETER = 'vivace_messenger_insight.doctor.type_names';
    private const string SERIALIZERS = 'vivace_messenger_insight.transports.serializers';

    public function process(ContainerBuilder $container): void
    {
        try {
            $result = $this->result($container);
        } catch (\Throwable) {
            // a class that cannot be loaded or a damaged attribute: no statement, never a broken container build
            $result = self::status('unavailable');
        }
        $container->setParameter(self::PARAMETER, $result);
    }

    /**
     * @param list<string> $unregistered
     * @param list<string> $uncertain
     *
     * @return array{status: string, checked: int, unregistered: list<string>, uncertain: list<string>}
     */
    private static function status(string $status, int $checked = 0, array $unregistered = [], array $uncertain = []): array
    {
        return ['status' => $status, 'checked' => $checked, 'unregistered' => $unregistered, 'uncertain' => $uncertain];
    }

    /**
     * @return array{status: string, checked: int, unregistered: list<string>, uncertain: list<string>}
     */
    private function result(ContainerBuilder $container): array
    {
        if (!$container->hasDefinition('messenger.transport.symfony_serializer')) {
            return self::status('not_applicable'); // without symfony/serializer, type names have no effect
        }
        $map = $container->getDefinition('messenger.transport.symfony_serializer')->getArguments()[3] ?? [];
        if (!\is_array($map)) {
            return self::status('unavailable');
        }
        $serializers = $container->hasParameter(self::SERIALIZERS) ? $container->getParameter(self::SERIALIZERS) : null;
        if (!\is_array($serializers)) {
            return self::status('unavailable');
        }
        $routing = [];
        if ($container->hasDefinition('messenger.senders_locator')) {
            $routing = $container->getDefinition('messenger.senders_locator')->getArguments()[0] ?? [];
            if (!\is_array($routing)) {
                return self::status('unavailable');
            }
        }
        $handled = [];
        foreach ($container->getDefinitions() as $definition) {
            if (HandlersLocator::class !== $definition->getClass()) {
                continue;
            }
            $handlers = $definition->getArguments()[0] ?? [];
            if (!\is_array($handlers)) {
                return self::status('unavailable');
            }
            $handled = [...$handled, ...array_keys($handlers)];
        }
        $anySymfony = \in_array(true, array_map(self::decodesTypeNames(...), $serializers), true);
        $checked = 0;
        $unregistered = [];
        $uncertain = [];
        foreach (array_unique(array_filter([...array_keys($routing), ...$handled], 'is_string')) as $class) {
            if (!class_exists($class)) {
                continue; // interfaces and wildcards: no attribute of a concrete message
            }
            foreach ((new \ReflectionClass($class))->getAttributes(AsMessage::class) as $attribute) {
                $name = $attribute->newInstance()->serializedTypeName;
                if (null === $name) {
                    continue;
                }
                ++$checked;
                if (($map[$name] ?? null) === $class) {
                    continue;
                }
                $senders = \is_array($routing[$class] ?? null) ? $routing[$class] : [];
                $decoders = array_map(static fn (mixed $sender): ?bool => \is_string($sender) ? self::decodesTypeNames($serializers[$sender] ?? null) : null, $senders);
                if (\in_array(true, $decoders, true)) {
                    $unregistered[] = $class;
                } elseif (\in_array(null, $decoders, true) || ([] === $senders && $anySymfony)) {
                    $uncertain[] = $class;
                }
            }
        }
        sort($unregistered);
        sort($uncertain);

        return self::status('checked', $checked, $unregistered, $uncertain);
    }

    /**
     * Whether an application serializer decodes the type header through the native type map (true), by class name
     * (false) or unknown (null).
     */
    private static function decodesTypeNames(mixed $class): ?bool
    {
        if (!\is_string($class)) {
            return null;
        }
        if (is_a($class, Serializer::class, true) || is_a($class, InteropSerializer::class, true)) {
            return true;
        }

        return is_a($class, PhpSerializer::class, true) ? false : null;
    }
}
