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
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Optional scheduler integration [tech-decisions/TD-062]: after the native AddScheduleMessengerPass it detects whether
 * the native scheduler is actually active (scheduler transport factory with Messenger), reads the registered schedule
 * providers and the actually registered scheduler receivers (transport definitions with a schedule:// DSN, including
 * application overrides). With "auto" and no active native scheduler the Insight scheduler services are removed; with
 * "true" the build fails. The native scheduler configuration is never changed.
 *
 * @internal
 */
final class SchedulerIntegrationPass implements CompilerPassInterface
{
    public const string PREFIX = 'vivace_messenger_insight.scheduler.';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::PREFIX.'inspector')) {
            return; // integration not configured (package missing, disabled or kill switch)
        }
        $mode = $container->hasParameter(self::PREFIX.'enabled') ? $container->getParameter(self::PREFIX.'enabled') : 'auto';
        $active = $container->hasDefinition('scheduler.messenger_transport_factory') && $container->hasDefinition('messenger.transport_factory');
        if (!$active) {
            if (true === $mode) {
                throw new InvalidConfigurationException('vivace_messenger_insight.scheduler.enabled: true requires an active native scheduler (symfony/scheduler with Messenger).');
            }
            foreach (array_keys($container->getDefinitions()) as $id) {
                if (str_starts_with($id, self::PREFIX)) {
                    $container->removeDefinition($id);
                }
            }
            foreach (array_keys($container->getAliases()) as $id) {
                if (str_starts_with((string) $container->getAlias($id), self::PREFIX)) {
                    $container->removeAlias($id);
                }
            }

            return;
        }
        // read only, for the doctor: whether scheduled messages follow the Messenger routing of their class
        if ($container->hasParameter('.scheduler.use_messenger_routing')) {
            $routing = $container->getParameter('.scheduler.use_messenger_routing');
            $container->setParameter(self::PREFIX.'messenger_routing', match ($routing) {
                true => 'enabled',
                false => 'disabled',
                null => 'not_set',
                default => 'unknown',
            });
        }
        $providers = [];
        foreach ($container->findTaggedServiceIds('scheduler.schedule_provider') as $id => $tags) {
            foreach ($tags as $attributes) {
                if (\is_array($attributes) && \is_string($attributes['name'] ?? null)) {
                    $providers[$attributes['name']] = new Reference($id);
                }
            }
        }
        ksort($providers);
        $receivers = [];
        $byId = [];
        foreach ($container->findTaggedServiceIds('messenger.receiver') as $id => $tags) {
            $dsn = $container->getDefinition($id)->getArguments()[0] ?? null;
            if (!\is_string($dsn) || !str_starts_with($dsn, 'schedule://')) {
                continue;
            }
            // the schedule name as the native transport factory reads it (host of the DSN)
            $name = parse_url($dsn, \PHP_URL_HOST);
            $alias = \is_array($tags[0] ?? null) && \is_string($tags[0]['alias'] ?? null) ? $tags[0]['alias'] : null;
            if (\is_string($name) && '' !== $name) {
                if (null !== $alias) {
                    $receivers[$alias] = $name;
                }
                $byId[$id] = $name; // messenger:consume also accepts the service id of a receiver
            }
        }
        $locator = ServiceLocatorTagPass::register($container, $providers);
        $container->getDefinition(self::PREFIX.'receivers')->replaceArgument(0, $receivers + $byId);
        $container->getDefinition(self::PREFIX.'task_ids')->replaceArgument(0, $locator);
        $container->getDefinition(self::PREFIX.'inspector')
            ->replaceArgument(0, $locator)
            ->replaceArgument(1, array_keys($providers));
    }
}
