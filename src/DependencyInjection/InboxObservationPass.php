<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Middleware\InboxMiddleware;
use Vivace\MessengerInsightBundle\Inbox\InboxDiagnostics;
use Vivace\MessengerInsightBundle\Inbox\ObservingInbox;

/**
 * Production inbox observation wiring (context binding). Native wiring of Symfony
 * Messenger 8.2 (MessengerBundle): the InboxMiddleware "messenger.middleware.inbox" receives a service locator of the
 * inboxes (transport name => inbox service) as argument 0; the setup command, the Doctrine schema listener and the
 * DispatchAfterCurrentBus middleware keep referencing the original inbox services and the middleware itself.
 *
 * This pass gives ONLY the middleware a new locator whose entries wrap the original inboxes with ObservingInbox; no
 * global decoration of the native DoctrineInbox. The internal structure is checked: the middleware class, a reference
 * to a service locator definition whose argument is a map of transport names to service references (or service
 * closures of references). Any other shape leaves the native wiring untouched and reports "unsupported_structure"
 * (controlled fallback, no skip detection).
 *
 * @internal
 */
final class InboxObservationPass implements CompilerPassInterface
{
    public const string DIAGNOSTICS = 'vivace_messenger_insight.inbox.diagnostics';
    private const string CONTEXT_STORE = 'vivace_messenger_insight.context_store';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('vivace_messenger_insight.enabled')) {
            return;
        }
        // native identity_stamps [tech-decisions/TD-032]: Insight never enables it; the Doctor shows the actual
        // configuration
        $flowContext = $container->hasDefinition('messenger.middleware.flow_context') ? ($container->getDefinition('messenger.middleware.flow_context')->getArguments()[0] ?? null) : null;
        $container->setParameter('vivace_messenger_insight.identity_stamps', \is_bool($flowContext) ? $flowContext : null);
        $status = 'not_configured';
        $transports = [];
        if (true !== $container->getParameter('vivace_messenger_insight.enabled')) {
            $status = 'disabled';
        } elseif ($container->hasDefinition('messenger.middleware.inbox') && $container->hasDefinition(self::CONTEXT_STORE)) {
            $wrapped = $this->wrap($container);
            $status = null === $wrapped ? 'unsupported_structure' : 'active';
            $transports = $wrapped ?? [];
        }
        $container->register(self::DIAGNOSTICS, InboxDiagnostics::class)
            ->setArguments([$status, $transports])
            ->setPublic(true);
    }

    /**
     * @return list<string>|null observed transports; null: unknown structure, nothing changed
     */
    private function wrap(ContainerBuilder $container): ?array
    {
        $middleware = $container->getDefinition('messenger.middleware.inbox');
        if (InboxMiddleware::class !== $container->getParameterBag()->resolveValue($middleware->getClass())) {
            return null;
        }
        $arguments = $middleware->getArguments();
        $locator = $arguments[0] ?? $arguments['$inboxes'] ?? null;
        if (!$locator instanceof Reference || !$container->hasDefinition((string) $locator)) {
            return null;
        }
        $locatorDefinition = $container->getDefinition((string) $locator);
        if (ServiceLocator::class !== $locatorDefinition->getClass()) {
            return null;
        }
        $services = $locatorDefinition->getArgument(0);
        if (!\is_array($services) || [] === $services) {
            return null;
        }
        $observing = [];
        foreach ($services as $transport => $service) {
            $inner = $service instanceof ServiceClosureArgument ? ($service->getValues()[0] ?? null) : $service;
            if (!$inner instanceof Reference || !\is_string($transport)) {
                return null; // unknown shape: leave the native wiring untouched
            }
            $id = '.vivace_messenger_insight.inbox_observer.'.$transport;
            $container->setDefinition($id, new Definition(ObservingInbox::class, [
                $inner,
                new Reference(self::CONTEXT_STORE),
                new Reference(self::DIAGNOSTICS),
            ]));
            $observing[$transport] = new Reference($id);
        }
        if (\array_key_exists(0, $arguments)) {
            $middleware->replaceArgument(0, ServiceLocatorTagPass::register($container, $observing));
        } else {
            $middleware->setArgument('$inboxes', ServiceLocatorTagPass::register($container, $observing));
        }

        return array_keys($observing);
    }
}
