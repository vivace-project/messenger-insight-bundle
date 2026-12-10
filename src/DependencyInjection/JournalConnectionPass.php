<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\DependencyInjection;

use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires the independent journal connection and enforces its safety conditions at container
 * build, for the automatically derived and for an explicitly configured connection:
 *  - the connection must exist as DoctrineBundle connection (no silent fallback);
 *  - it must be dedicated: its connection service, resolved through all service aliases, must neither be the service
 *    of another configured Doctrine connection (e.g. the default business connection) nor the connection of any
 *    entity manager (also resolved through aliases) - independence is never judged on service id strings alone;
 *  - it must have its own server session and independent single-statement inserts: no persistent connection (DBAL
 *    option or PDO::ATTR_PERSISTENT; identical parameters would share one server session), auto-commit not disabled,
 *    no primary/read-replica connection (writes and the verification SELECT must use the same primary session).
 * A violated or not reliably assessable condition (e.g. an environment placeholder for "persistent") rejects the
 * configuration. Business connections are never changed. Not detectable: direct use of the journal connection by
 * application code (DBAL calls, a Doctrine transport on it) and service changes by application compiler passes that
 * run after this pass; both are documented. Application wrapper classes stay allowed and are not judged here
 * [tech-decisions/TD-114] (logging and profiling of an explicit connection follow the application); the
 * primary/read-replica wrapper
 * is rejected.
 * The journal time budgets are attached as DBAL driver middleware to this connection only (tag "doctrine.middleware"
 * with the connection attribute, see the bundle class).
 *
 * @internal
 */
final class JournalConnectionPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('vivace_messenger_insight.journal.connection')) {
            return; // kill-switch
        }
        $name = $container->getParameter('vivace_messenger_insight.journal.connection');
        $mode = $container->getParameter('vivace_messenger_insight.journal.connection_mode');
        \assert(\is_string($name) && \is_string($mode));
        $connections = $container->hasParameter('doctrine.connections') ? $container->getParameter('doctrine.connections') : [];
        if (!\is_array($connections) || !isset($connections[$name])) {
            throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" is not configured. With journal.connection "auto" it is derived from the connection of the configured entity manager; otherwise configure the named connection in DoctrineBundle.', $name));
        }
        $default = $container->hasParameter('doctrine.default_connection') ? $container->getParameter('doctrine.default_connection') : null;
        if ('auto' !== $mode && $name === $default) {
            throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" is the default business connection; the journal needs an independent connection.', $name));
        }
        $serviceId = $connections[$name];
        if (!\is_string($serviceId)) {
            throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" has no service id.', $name));
        }
        $journal = self::resolve($container, $serviceId);
        foreach ($connections as $other => $otherId) {
            if ($other !== $name && \is_string($otherId) && self::resolve($container, $otherId) === $journal) {
                throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" shares its connection service with the Doctrine connection "%s" (service aliases resolved); the journal needs a dedicated connection.', $name, (string) $other));
            }
        }
        $managers = $container->hasParameter('doctrine.entity_managers') ? $container->getParameter('doctrine.entity_managers') : [];
        foreach (\is_array($managers) ? $managers : [] as $manager => $managerId) {
            if (!\is_string($managerId) || !$container->has($managerId)) {
                continue;
            }
            $reference = self::argument($container->findDefinition($managerId), 0);
            if ($reference instanceof Reference && self::resolve($container, (string) $reference) === $journal) {
                throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" is used by the entity manager "%s" (service aliases resolved); the journal needs a dedicated connection.', $name, (string) $manager));
            }
        }
        if ($container->hasDefinition($journal)) {
            self::assertSafe($container, $container->getDefinition($journal), $name);
        }
        $container->setAlias('vivace_messenger_insight.journal.connection', $serviceId);
    }

    private static function resolve(ContainerBuilder $container, string $id): string
    {
        $seen = [];
        while ($container->hasAlias($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = (string) $container->getAlias($id);
        }

        return $id;
    }

    /**
     * Effective constructor argument: a ChildDefinition (DoctrineBundle defines connections and entity managers as
     * children) keeps replaced arguments under "index_N".
     */
    private static function argument(Definition $definition, int $index): mixed
    {
        $arguments = $definition->getArguments();

        return \array_key_exists('index_'.$index, $arguments) ? $arguments['index_'.$index] : ($arguments[$index] ?? null);
    }

    private static function assertSafe(ContainerBuilder $container, Definition $definition, string $name): void
    {
        $params = self::argument($definition, 0);
        $params = \is_array($params) ? $params : [];
        $driverOptions = \is_array($params['driverOptions'] ?? null) ? $params['driverOptions'] : [];
        $persistentOption = $driverOptions[\PDO::ATTR_PERSISTENT] ?? $driverOptions[(string) \PDO::ATTR_PERSISTENT] ?? $driverOptions['PDO::ATTR_PERSISTENT'] ?? false;
        if ((\array_key_exists('persistent', $params) && false !== $params['persistent']) || false !== $persistentOption) {
            throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" is (or may be) persistent; a persistent connection can share the server session with a business connection. Configure it with persistent: false and without PDO::ATTR_PERSISTENT.', $name));
        }
        $wrapper = $params['wrapperClass'] ?? $definition->getClass();
        if (isset($params['primary']) || isset($params['replica']) || (\is_string($wrapper) && is_a($wrapper, PrimaryReadReplicaConnection::class, true))) {
            throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" is a primary/read-replica connection; the journal writes and verifies on one primary session. Configure a connection without replicas.', $name));
        }
        $configuration = self::argument($definition, 1);
        if ($configuration instanceof Reference && $container->has((string) $configuration)) {
            foreach ($container->findDefinition((string) $configuration)->getMethodCalls() as $call) {
                $arguments = \is_array($call) && \is_array($call[1] ?? null) ? $call[1] : [];
                if (\is_array($call) && 'setAutoCommit' === ($call[0] ?? null) && true !== ($arguments[0] ?? null)) {
                    throw new \LogicException(\sprintf('Messenger Insight journal connection "%s" has auto-commit disabled (or not statically known); journal inserts must be independent single-statement transactions. Configure auto_commit: true.', $name));
                }
            }
        }
    }
}
