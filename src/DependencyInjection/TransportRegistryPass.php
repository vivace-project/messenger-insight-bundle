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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Middleware\DispatchOnFailureMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;

/**
 * Native transport discovery for the TransportRegistry and the action guard verification. Runs after the native
 * MessengerPass:
 *
 *  - transports from the native messenger.receiver tags (alias = transport name), failure transports from the tag
 *    attribute is_failure_transport;
 *  - the failure transport of each transport from the native SendFailedMessageToFailureTransportListener locator,
 *    validated defensively; an unknown structure makes the mapping "unknown" (no name heuristics);
 *  - outboxes from the native OutboxSender definitions;
 *  - declared alias groups validated: known names, no contradictory remove opt-ins (conflicts that are only
 *    detectable at runtime disable the capability there);
 *  - per bus: the native send_message middleware with an event dispatcher (the sender guard listens to its
 *    SendMessageToTransportsEvent) and the action guard middleware after it. A bus without both cannot be secured:
 *    administrative retries through it are refused [tech-decisions/TD-050].
 *
 * @internal
 */
final class TransportRegistryPass implements CompilerPassInterface
{
    public const string REGISTRY = 'vivace_messenger_insight.transport_registry';
    public const string ACTIONS = 'vivace_messenger_insight.message_actions';
    public const string TRIGGER = 'vivace_messenger_insight.scheduler.task_trigger';
    public const string GUARD_MIDDLEWARE = 'vivace_messenger_insight.action_guard_middleware';
    public const string ISOLATION_MIDDLEWARE = 'vivace_messenger_insight.action_failure_isolation_middleware';
    public const string DOCTOR = 'vivace_messenger_insight.doctor';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::REGISTRY)) {
            return;
        }
        $transports = [];
        $failures = [];
        foreach ($container->findTaggedServiceIds('messenger.receiver') as $id => $tags) {
            foreach ($tags as $attributes) {
                if (\is_array($attributes) && \is_string($attributes['alias'] ?? null) && 'messenger.transport.'.$attributes['alias'] === $id) {
                    $transports[$attributes['alias']] = $id;
                    if (true === ($attributes['is_failure_transport'] ?? false)) {
                        $failures[] = $attributes['alias'];
                    }
                }
            }
        }
        ksort($transports);
        [$failureMap, $known] = self::failureMap($container, $transports);
        $outboxes = [];
        foreach ($container->getDefinitions() as $definition) {
            $arguments = OutboxSender::class === $definition->getClass() ? $definition->getArguments() : [];
            // native positional definition only; another structure (e.g. named arguments) is simply not mapped
            if (\is_string($arguments[2] ?? null) && \is_string($arguments[3] ?? null)) {
                $outboxes[$arguments[2]] = $arguments[3];
            }
        }
        /** @var list<list<string>> $groups */
        $groups = $container->getParameter('vivace_messenger_insight.transports.alias_groups');
        /** @var array<string, bool> $optIns */
        $optIns = $container->getParameter('vivace_messenger_insight.transports.remove_opt_ins');
        $allowRemove = true === $container->getParameter('vivace_messenger_insight.transports.allow_remove');
        /** @var array<string, float> $timeouts */
        $timeouts = $container->getParameter('vivace_messenger_insight.transports.operation_timeouts');
        /** @var list<string> $declared */
        $declared = $container->getParameter('vivace_messenger_insight.transports.retry_declared_async');
        foreach ([...array_merge([], ...$groups), ...array_keys($optIns), ...array_keys($timeouts), ...$declared] as $name) {
            if (!isset($transports[$name])) {
                throw new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports: "%s" is not a configured Messenger transport (known: %s).', $name, implode(', ', array_keys($transports)) ?: 'none'));
            }
        }
        foreach ($groups as $group) {
            $remove = array_unique(array_map(static fn (string $name): bool => \in_array($name, $failures, true) || ($optIns[$name] ?? $allowRemove), $group));
            if (\count($remove) > 1) {
                throw new InvalidConfigurationException(\sprintf('vivace_messenger_insight.transports.alias_groups: the transports %s address the same physical target but allow remove differently; aliases must not allow contradictory removes.', implode(', ', $group)));
            }
        }

        $container->getDefinition(self::REGISTRY)
            ->replaceArgument(0, ServiceLocatorTagPass::register($container, array_map(static fn (string $id): Reference => new Reference($id), $transports)))
            ->replaceArgument(1, array_keys($transports))
            ->replaceArgument(2, $failures)
            ->replaceArgument(3, $failureMap)
            ->replaceArgument(4, $known)
            ->replaceArgument(5, $outboxes);

        if ($container->hasDefinition(self::ACTIONS)) {
            $container->getDefinition(self::ACTIONS)
                ->replaceArgument(7, self::guardedBuses($container))
                ->replaceArgument(8, self::defaultBus($container));
        }
        if ($container->hasDefinition(self::DOCTOR)) {
            // the doctor reads the secured buses and probes the serializer chain of every transport (in memory only)
            $serializers = [];
            foreach (array_keys($transports) as $name) {
                $id = '.messenger.transport.'.$name.'.signing_serializer';
                if ($container->has($id)) {
                    $serializers[$name] = new Reference($id);
                }
            }
            $container->getDefinition(self::DOCTOR)
                ->setArgument('$guardedBuses', self::guardedBuses($container))
                ->setArgument('$serializers', ServiceLocatorTagPass::register($container, $serializers));
        }
        if ($container->hasDefinition(self::TRIGGER)) {
            // the manual scheduler trigger uses the same safeguarded buses as the retry
            $container->getDefinition(self::TRIGGER)
                ->setArgument('$guardedBuses', self::guardedBuses($container))
                ->setArgument('$defaultBus', self::defaultBus($container));
        }
    }

    /**
     * @param array<string, string> $transports name => service id
     *
     * @return array{0: array<string, ?string>, 1: bool}
     */
    private static function failureMap(ContainerBuilder $container, array $transports): array
    {
        $listener = 'messenger.failure.send_failed_message_to_failure_transport_listener';
        if (!$container->hasDefinition($listener)) {
            return [array_fill_keys(array_keys($transports), null), true]; // no failure transport configured: valid state
        }
        try {
            $locator = $container->getDefinition($listener)->getArgument(0);
            $map = self::locatorMap($container, $locator);
            if (null === $map) {
                return [[], false];
            }
            $names = array_flip($transports);
            $result = [];
            foreach (array_keys($transports) as $name) {
                $id = $map[$name] ?? null;
                if (null !== $id && !isset($names[$id])) {
                    return [[], false]; // not a known transport service: structure not understood
                }
                $result[$name] = null === $id ? null : $names[$id];
            }

            return [$result, true];
        } catch (\Throwable) {
            return [[], false];
        }
    }

    /**
     * @return array<string, string>|null key => service id, null for an unknown structure
     */
    private static function locatorMap(ContainerBuilder $container, mixed $locator): ?array
    {
        if ($locator instanceof Reference) {
            $definition = $container->findDefinition((string) $locator);
            $locator = $definition->getArguments()[0] ?? null;
        }
        if ($locator instanceof ServiceLocatorArgument) {
            $locator = $locator->getValues();
        }
        if (!\is_array($locator)) {
            return null;
        }
        $map = [];
        foreach ($locator as $key => $value) {
            if ($value instanceof ServiceClosureArgument) {
                $value = $value->getValues()[0] ?? null;
            }
            if (!\is_string($key) || !$value instanceof Reference) {
                return null;
            }
            $map[$key] = self::resolveId($container, (string) $value);
        }

        return $map;
    }

    private static function resolveId(ContainerBuilder $container, string $id): string
    {
        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }

        return $id;
    }

    /**
     * @return array<string, bool> bus service id => secured
     */
    private static function guardedBuses(ContainerBuilder $container): array
    {
        $result = [];
        foreach (array_keys($container->findTaggedServiceIds('messenger.bus')) as $bus) {
            $result[$bus] = false;
            try {
                $middleware = $container->getDefinition($bus)->getArgument(0);
                if (!$middleware instanceof IteratorArgument) {
                    continue;
                }
                $ids = array_map(static fn (mixed $reference): string => $reference instanceof Reference ? (string) $reference : '', $middleware->getValues());
                $send = null;
                $onFailure = null;
                foreach ($ids as $position => $id) {
                    $class = '' === $id ? null : self::classOf($container, $id);
                    if (DispatchOnFailureMiddleware::class === $class) {
                        $onFailure ??= $position;
                    }
                    if (SendMessageMiddleware::class === $class) {
                        $send ??= $position;
                    }
                }
                $guard = array_search(self::GUARD_MIDDLEWARE, $ids, true);
                $isolation = array_search(self::ISOLATION_MIDDLEWARE, $ids, true);
                // when the bus dispatches failure messages, the isolation must sit inside dispatch_on_failure
                $isolated = null === $onFailure || (false !== $isolation && $isolation > $onFailure && (null === $send || $isolation < $send));
                $result[$bus] = null !== $send && false !== $guard && $guard > $send && $isolated && self::dispatchesEvents($container, $ids[$send]);
            } catch (\Throwable) {
                $result[$bus] = false;
            }
        }

        return $result;
    }

    private static function defaultBus(ContainerBuilder $container): ?string
    {
        return $container->hasAlias('messenger.default_bus') ? self::resolveId($container, 'messenger.default_bus') : ($container->hasParameter('messenger.default_bus') && \is_string($bus = $container->getParameter('messenger.default_bus')) ? $bus : null);
    }

    private static function classOf(ContainerBuilder $container, string $id): ?string
    {
        $definition = $container->findDefinition($id);
        while ($definition instanceof ChildDefinition && null === $definition->getClass()) {
            $definition = $container->findDefinition($definition->getParent());
        }

        return $definition->getClass();
    }

    /**
     * The native send_message middleware dispatches SendMessageToTransportsEvent only with an event dispatcher.
     */
    private static function dispatchesEvents(ContainerBuilder $container, string $id): bool
    {
        $definition = $container->findDefinition($id);
        $argument = null;
        while (true) {
            $arguments = $definition->getArguments();
            if (\array_key_exists(1, $arguments) || \array_key_exists('index_1', $arguments)) {
                $argument = $arguments[1] ?? $arguments['index_1'];
                break;
            }
            if (!$definition instanceof ChildDefinition) {
                break;
            }
            $definition = $container->findDefinition($definition->getParent());
        }

        return $argument instanceof Reference || $argument instanceof Definition;
    }
}
