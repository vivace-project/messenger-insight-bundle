<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Serialization\ClaimCheckSerializer;
use Symfony\Component\Messenger\Transport\Serialization\IdentityStampHeaderMapper;
use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Vivace\MessengerInsightBundle\Transport\InsightHeaderMapper;
use Vivace\MessengerInsightBundle\Transport\InsightStampStripper;
use Vivace\MessengerInsightBundle\Transport\StampPolicySerializer;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;

/**
 * Applies the transport stamp policy to the configured Messenger
 * transports whose effective mode is "none" or "interop"; "native" transports stay untouched (no global decoration of
 * the application's serializers).
 *
 * Native wiring (Symfony Messenger 8.2, MessengerBundle): the transport's serializer argument is
 * ".messenger.transport.<name>.signing_serializer" (optionally inside a ClaimCheckSerializer); without signed message
 * types MessengerPass turns that id into an alias of the application's serializer. The policy serializer replaces the
 * application's serializer INSIDE that chain (the signing serializer and the decode-failure middleware's serializer
 * locator reference the same id): Insight stamps are removed before anything is serialized or signed, and the native
 * signature is verified before the policy changes anything. An unknown structure is rejected with a clear message
 * instead of a silent partial policy.
 *
 * Interop: separate native InteropSerializer definition per transport [tech-decisions/TD-078], copied from the
 * application's
 * InteropSerializer definition, with an Insight stamp stripper as inner serializer and the transport's Insight header
 * mapper appended to the application's mapper list. The Insight mapper is never registered globally. Another serializer
 * class cannot carry the interop contract: the configuration is rejected (no replacement of foreign serializers).
 *
 * Outbox: an outbox transport (argument 1 of a native OutboxSender) takes over "none" from a target transport without
 * an explicit own policy; it never inherits "interop" (it uses the native default serializer).
 *
 * The kill-switch keeps the boundaries: none and the defensive interop decoding stay; the header mapper,
 * export, import and encode-time queue time are left out.
 *
 * @internal
 */
final class StampPolicyPass implements CompilerPassInterface
{
    use PriorityTaggedServiceTrait;

    public const string DIAGNOSTICS = 'vivace_messenger_insight.transport.diagnostics';
    public const string REDACTION = 'vivace_messenger_insight.transport.redaction';
    public const string METADATA = 'vivace_messenger_insight.metadata';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('vivace_messenger_insight.transports.default')) {
            return;
        }
        /** @var array<string, string|bool> $default */
        $default = $container->getParameter('vivace_messenger_insight.transports.default');
        /** @var array<string, array<string, string|bool>> $overrides */
        $overrides = $container->getParameter('vivace_messenger_insight.transports.overrides');
        $enabled = true === $container->getParameter('vivace_messenger_insight.enabled');
        $transports = self::transports($container);
        foreach ($transports as $name => $id) {
            $dsn = $container->getDefinition($id)->getArguments()[0] ?? null;
            if (!\is_string($dsn) || !str_starts_with($dsn, 'schedule://')) {
                continue;
            }
            // the native scheduler transport generates messages and serializes nothing: no policy to apply; the policy
            // of the target transport applies when a scheduled message is redispatched
            if (isset($overrides[$name])) {
                throw new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports.overrides: "%s" is a scheduler transport; it serializes nothing, the stamp policy of its target transports applies.', $name));
            }
            unset($transports[$name]);
        }
        foreach (array_keys($overrides) as $name) {
            if (!isset($transports[$name])) {
                throw new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports.overrides: "%s" is not a configured Messenger transport (known: %s).', $name, implode(', ', array_keys($transports)) ?: 'none'));
            }
        }
        $outboxTargets = self::outboxTargets($container);

        $effective = [];
        foreach ($transports as $name => $id) {
            $effective[$name] = ($overrides[$name] ?? []) + $default;
        }
        foreach ($outboxTargets as $outbox => $targets) {
            if (!isset($effective[$outbox]) || isset($overrides[$outbox]['stamp_mode'])) {
                continue;
            }
            // a target's strict none reaches its outbox; otherwise the configured default applies, except "interop"
            // (the outbox uses the native default serializer)
            $strict = array_any($targets, static fn (string $target): bool => 'none' === ($effective[$target]['stamp_mode'] ?? null));
            $effective[$outbox]['stamp_mode'] = $strict || 'none' === $default['stamp_mode'] ? 'none' : 'native';
        }

        $serializers = [];
        foreach ($transports as $name => $id) {
            $mode = (string) $effective[$name]['stamp_mode'];
            if ('native' === $mode) {
                // read-only assessment for the diagnostics (foreign serializers are never replaced)
                $serializers[$name] = self::serializerClass($container, self::chain($container, $name, $id)[0] ?? null);
                continue;
            }
            if (!$container->has(self::DIAGNOSTICS)) {
                $container->register(self::DIAGNOSTICS, TransportDiagnostics::class)
                    ->setArguments([new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]);
            }
            $serializers[$name] = self::serializerClass($container, $this->decorate($container, $name, $id, $mode, $effective[$name], $enabled));
        }
        $container->setParameter('vivace_messenger_insight.transports.effective', $effective);
        $container->setParameter('vivace_messenger_insight.transports.serializers', $serializers);
    }

    /**
     * @param array<string, string|bool> $policy
     *
     * @return string the application's serializer service id behind the policy
     */
    private function decorate(ContainerBuilder $container, string $name, string $transportId, string $mode, array $policy, bool $enabled): string
    {
        $signingId = '.messenger.transport.'.$name.'.signing_serializer';
        $chain = self::chain($container, $name, $transportId);
        if (null === $chain) {
            throw self::unsupported($name, 'its serializer is not the native per-transport serializer chain of a known structure');
        }
        [$applicationSerializer, $signing] = $chain;

        $diagnostics = new Reference(self::DIAGNOSTICS);
        $inner = new Reference($applicationSerializer);
        if ('interop' === $mode) {
            $inner = new Reference($this->interopCopy($container, $name, $applicationSerializer, $policy, $enabled));
        }
        $wrapperId = '.vivace_messenger_insight.transport.'.$name.'.stamp_policy';
        $container->setDefinition($wrapperId, new Definition(StampPolicySerializer::class, [$inner, $mode, $enabled, $diagnostics]));
        if (null === $signing) {
            $container->setAlias($signingId, $wrapperId);
        } else {
            $signing->replaceArgument(0, new Reference($wrapperId));
        }

        return $applicationSerializer;
    }

    /**
     * @param array<string, string|bool> $policy
     */
    private function interopCopy(ContainerBuilder $container, string $name, string $serializerId, array $policy, bool $enabled): string
    {
        $id = $serializerId;
        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }
        $definition = $container->hasDefinition($id) ? $container->getDefinition($id) : null;
        $class = null === $definition ? null : $container->getParameterBag()->resolveValue($definition->getClass());
        if (null !== $definition && ([] !== $definition->getMethodCalls() || null !== $definition->getConfigurator() || [] !== $definition->getProperties() || self::isDecorated($container, $serializerId, $id))) {
            // a copy would silently bypass the application's decorators or configuration
            throw new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports: the transport "%s" uses stamp_mode "interop", but its InteropSerializer "%s" is decorated or configured beyond its constructor arguments. Insight builds a transport-specific copy of the native InteropSerializer and does not replace or bypass application decorators; use an undecorated InteropSerializer definition for this transport or stamp_mode "none".', $name, $serializerId));
        }
        if (null === $definition || $definition instanceof ChildDefinition || null !== $definition->getFactory() || InteropSerializer::class !== $class) {
            throw new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports: the transport "%s" uses stamp_mode "interop", but its serializer "%s" is not a native InteropSerializer definition. Insight metadata crosses an interop boundary only as x-insight-* headers of the native InteropSerializer; configure e.g. "serializer: messenger.transport.interop_serializer" for this transport, or use stamp_mode "none".', $name, $serializerId));
        }
        $original = self::argument($definition, 0, '$inner');
        $messageType = self::argument($definition, 1, '$messageType');
        $mappers = $this->mappers($container, $definition, $name);

        $stripperId = '.vivace_messenger_insight.transport.'.$name.'.interop_inner';
        $container->setDefinition($stripperId, new Definition(InsightStampStripper::class, [$original, new Reference(self::DIAGNOSTICS)]));
        if ($enabled && $container->has(self::REDACTION)) {
            $mapperId = '.vivace_messenger_insight.transport.'.$name.'.header_mapper';
            $container->setDefinition($mapperId, new Definition(InsightHeaderMapper::class, [
                $name,
                new Reference(self::REDACTION),
                new Reference(self::DIAGNOSTICS),
                new Reference(self::METADATA, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                true === ($policy['accept_headers'] ?? false),
                true === ($policy['export_labels'] ?? false),
                true === ($policy['import_labels'] ?? false),
                true === ($policy['export_tags'] ?? false),
                true === ($policy['import_tags'] ?? false),
                true === ($policy['export_schedule_run_id'] ?? false),
            ]));
            $mappers[] = new Reference($mapperId);
        }
        $copyId = '.vivace_messenger_insight.transport.'.$name.'.interop_serializer';
        $container->setDefinition($copyId, new Definition(InteropSerializer::class, [new Reference($stripperId), $messageType, new IteratorArgument($mappers)]));

        return $copyId;
    }

    /**
     * The application's mapper list of its InteropSerializer definition, resolved to a fixed list (the transport's own
     * copy must not pick up a globally tagged Insight mapper).
     *
     * @return list<mixed>
     */
    private function mappers(ContainerBuilder $container, Definition $definition, string $name): array
    {
        $hasArgument = \array_key_exists(2, $definition->getArguments()) || \array_key_exists('$stampHeaderMappers', $definition->getArguments());
        if (!$hasArgument) {
            return [new Definition(IdentityStampHeaderMapper::class)]; // the native default
        }
        $mappers = self::argument($definition, 2, '$stampHeaderMappers');
        if ($mappers instanceof TaggedIteratorArgument) {
            return array_values($this->findAndSortTaggedServices($mappers, $container));
        }
        if ($mappers instanceof IteratorArgument) {
            return array_values($mappers->getValues());
        }
        if (\is_array($mappers)) {
            return array_values($mappers);
        }
        throw self::unsupported($name, 'the stamp header mappers of its InteropSerializer have an unknown structure');
    }

    /**
     * The application's serializer behind the native per-transport chain and the signing child definition (null when
     * MessengerPass made the signing id an alias); null for an unknown structure.
     *
     * @return array{0: string, 1: ?ChildDefinition}|null
     */
    private static function chain(ContainerBuilder $container, string $name, string $transportId): ?array
    {
        $signingId = '.messenger.transport.'.$name.'.signing_serializer';
        $serializerArgument = $container->getDefinition($transportId)->getArguments()[2] ?? null;
        $chain = $serializerArgument instanceof Reference ? (string) $serializerArgument : '';
        if ($container->hasDefinition($chain) && ClaimCheckSerializer::class === $container->getDefinition($chain)->getClass()) {
            $inner = $container->getDefinition($chain)->getArgument(0);
            $chain = $inner instanceof Reference ? (string) $inner : '';
        }
        if ($chain !== $signingId) {
            return null;
        }
        if ($container->hasAlias($signingId)) {
            return [(string) $container->getAlias($signingId), null];
        }
        if ($container->hasDefinition($signingId) && ($signing = $container->getDefinition($signingId)) instanceof ChildDefinition && ($argument = $signing->getArgument(0)) instanceof Reference) {
            return [(string) $argument, $signing];
        }

        return null;
    }

    /**
     * Class of the application's serializer (aliases followed), null when not determinable at compile time.
     */
    private static function serializerClass(ContainerBuilder $container, ?string $id): ?string
    {
        if (null === $id) {
            return null;
        }
        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }
        if (!$container->hasDefinition($id)) {
            return null;
        }
        $definition = $container->getDefinition($id);
        if ($definition instanceof ChildDefinition) {
            return null;
        }
        $class = $container->getParameterBag()->resolveValue($definition->getClass());

        return \is_string($class) ? $class : null; // the declared class (also for factory definitions)
    }

    private static function isDecorated(ContainerBuilder $container, string ...$ids): bool
    {
        foreach ($container->getDefinitions() as $definition) {
            $decorated = $definition->getDecoratedService();
            if (null !== $decorated && \in_array($decorated[0], $ids, true)) {
                return true;
            }
        }

        return false;
    }

    private static function argument(Definition $definition, int $index, string $named): mixed
    {
        $arguments = $definition->getArguments();

        return \array_key_exists($index, $arguments) ? $arguments[$index] : ($arguments[$named] ?? null);
    }

    /**
     * @return array<string, string> transport name => service id
     */
    private static function transports(ContainerBuilder $container): array
    {
        $transports = [];
        foreach ($container->findTaggedServiceIds('messenger.receiver') as $id => $tags) {
            foreach ($tags as $attributes) {
                if (\is_array($attributes) && \is_string($attributes['alias'] ?? null) && 'messenger.transport.'.$attributes['alias'] === $id) {
                    $transports[$attributes['alias']] = $id;
                }
            }
        }

        return $transports;
    }

    /**
     * @return array<string, list<string>> outbox transport name => target transport names (native OutboxSender)
     */
    private static function outboxTargets(ContainerBuilder $container): array
    {
        $targets = [];
        foreach ($container->getDefinitions() as $definition) {
            if (OutboxSender::class !== $definition->getClass()) {
                continue;
            }
            // native positional definition only (named arguments of an application definition would throw)
            $target = $definition->getArguments()[2] ?? null;
            $outbox = $definition->getArguments()[3] ?? null;
            if (\is_string($target) && \is_string($outbox)) {
                $targets[$outbox][] = $target;
            }
        }

        return $targets;
    }

    private static function unsupported(string $name, string $reason): InvalidConfigurationException
    {
        return new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports: the stamp policy of the transport "%s" cannot be applied safely: %s. Insight does not claim an unverified policy.', $name, $reason));
    }
}
