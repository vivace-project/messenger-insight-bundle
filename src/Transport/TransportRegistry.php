<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Native transport registry: the configured transports, their failure
 * transports and outboxes come from the native Messenger service structures (TransportRegistryPass), the capabilities
 * from the actual transport object - never from a transport name. A transport that cannot be created is isolated as
 * unavailable. Metadata is kept for the service lifetime.
 *
 * Aliases of one physical target: declared groups (transports.alias_groups) plus reliably detectable native
 * information (native Doctrine transports with the same DBAL connection object, table and queue). No generic
 * topology detection: different connection services to one database are only known when declared.
 *
 * @internal the public read API is the QueueInspector, the mutating API MessageActions
 */
final class TransportRegistry
{
    /** Exact receiver classes whose membership can be confirmed positively (queue- or stream-bound find). */
    private const array VERIFIED_RECEIVERS = [NativeTransportIntrospection::DOCTRINE, NativeTransportIntrospection::REDIS];

    /** @var array<string, TransportInfo>|null */
    private ?array $infos = null;
    /** @var array<string, object|null> */
    private array $objects = [];
    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param list<string>           $names
     * @param list<string>           $failureNames
     * @param array<string, ?string> $failureMap          transport => its failure transport (null: none), only when known
     * @param array<string, string>  $outboxes            target transport => outbox transport
     * @param array<string, bool>    $removeOptIns        per-transport override of $allowRemove
     * @param list<list<string>>     $declaredAliasGroups
     */
    public function __construct(
        private readonly ContainerInterface $transports,
        private readonly array $names,
        private readonly array $failureNames,
        private readonly array $failureMap,
        private readonly bool $failureMappingKnown,
        private readonly array $outboxes = [],
        private readonly bool $allowRemove = false,
        private readonly array $removeOptIns = [],
        private readonly array $declaredAliasGroups = [],
        private readonly bool $allowPayloadView = true,
    ) {
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return $this->names;
    }

    public function get(string $name): ?TransportInfo
    {
        return $this->infos()[$name] ?? null;
    }

    /**
     * @return list<TransportInfo>
     */
    public function all(): array
    {
        return array_values($this->infos());
    }

    /**
     * The actual transport object (receiver and sender), null when it could not be created.
     */
    public function transport(string $name): ?object
    {
        if (!\array_key_exists($name, $this->objects)) {
            $this->objects[$name] = null;
            if (\in_array($name, $this->names, true)) {
                try {
                    $transport = $this->transports->get($name);
                    $this->objects[$name] = \is_object($transport) ? $transport : null;
                } catch (\Throwable $e) {
                    $this->errors[$name] = 'transport_unavailable'; // no message: it may contain a DSN
                }
            }
        }

        return $this->objects[$name];
    }

    /**
     * Whether the given name is a configured transport (also when its object cannot be created).
     */
    public function has(string $name): bool
    {
        return \in_array($name, $this->names, true);
    }

    /**
     * @return array<string, TransportInfo>
     */
    private function infos(): array
    {
        if (null !== $this->infos) {
            return $this->infos;
        }
        $physical = [];
        foreach ($this->names as $name) {
            $transport = $this->transport($name);
            $doctrine = null === $transport ? null : NativeTransportIntrospection::doctrine($transport);
            if (null !== $doctrine) {
                $physical[$name] = 'doctrine:'.spl_object_id($doctrine['connection']).':'.$doctrine['table'].':'.$doctrine['queue'];
            }
        }
        $groups = [];
        foreach ($this->declaredAliasGroups as $group) {
            $groups[] = $group;
        }
        foreach (array_unique($physical) as $key) {
            $members = array_keys($physical, $key, true);
            if (\count($members) > 1) {
                $groups[] = $members;
            }
        }
        $aliases = [];
        foreach ($groups as $group) {
            foreach ($group as $member) {
                $aliases[$member] = array_values(array_unique([...$aliases[$member] ?? [], ...array_diff($group, [$member])]));
            }
        }
        $infos = [];
        foreach ($this->names as $name) {
            $infos[$name] = $this->info($name, $aliases[$name] ?? []);
        }
        // aliases of one physical target must not allow contradictory removes or retries [tech-decisions/TD-054]:
        // restrict the group
        foreach ($infos as $name => $info) {
            if ([] === $info->aliases) {
                continue;
            }
            $members = [$info, ...array_values(array_filter(array_map(static fn (string $alias): ?TransportInfo => $infos[$alias] ?? null, $info->aliases)))];
            $remove = $info->remove;
            if ($remove->isSupported() && !array_all($members, static fn (TransportInfo $member): bool => $member->remove->isSupported())) {
                $remove = Capability::disabled('alias_conflict');
            }
            $retry = $info->retry;
            if ($retry->isSupported() && !array_all($members, static fn (TransportInfo $member): bool => $member->isFailureTransport)) {
                $retry = Capability::disabled('alias_conflict'); // a failure alias of a regular queue would redispatch regular messages
            }
            if ($remove !== $info->remove || $retry !== $info->retry) {
                $infos[$name] = new TransportInfo($info->name, $info->available, $info->error, $info->class, $info->category, $info->isFailureTransport, $info->failureMapping, $info->failureTransport, $info->outboxFor, $info->outbox, $info->countSemantics, $info->count, $info->list, $info->find, $info->payload, $retry, $remove, $info->aliases, $info->idFormat);
            }
        }

        return $this->infos = $infos;
    }

    /**
     * @param list<string> $aliases
     */
    private function info(string $name, array $aliases): TransportInfo
    {
        $failure = \in_array($name, $this->failureNames, true);
        $mapping = !$this->failureMappingKnown ? TransportInfo::FAILURE_UNKNOWN : (null === ($this->failureMap[$name] ?? null) ? TransportInfo::FAILURE_NONE : TransportInfo::FAILURE_KNOWN);
        $outboxFor = array_keys($this->outboxes, $name, true);
        $transport = $this->transport($name);
        if (null === $transport) {
            $unavailable = Capability::unavailable($this->errors[$name] ?? 'transport_unavailable');

            return new TransportInfo($name, false, $this->errors[$name] ?? 'transport_unavailable', null, $failure ? TransportInfo::CATEGORY_FAILURE : TransportInfo::CATEGORY_ASYNC, $failure, $mapping, $this->failureMap[$name] ?? null, $outboxFor, $this->outboxes[$name] ?? null, null, $unavailable, $unavailable, $unavailable, $unavailable, $unavailable, $unavailable, $aliases, null);
        }
        $class = $transport::class;
        $category = match (true) {
            NativeTransportIntrospection::SYNC === $class => TransportInfo::CATEGORY_SYNC,
            is_a($transport, NativeTransportIntrospection::SCHEDULER) => TransportInfo::CATEGORY_SCHEDULER,
            $failure => TransportInfo::CATEGORY_FAILURE,
            default => TransportInfo::CATEGORY_ASYNC,
        };
        $applicable = \in_array($category, [TransportInfo::CATEGORY_ASYNC, TransportInfo::CATEGORY_FAILURE], true);
        $notApplicable = Capability::notApplicable(TransportInfo::CATEGORY_SYNC === $category ? 'sync_transport' : 'scheduler_transport');
        $count = match (true) {
            !$applicable => $notApplicable,
            $transport instanceof MessageCountAwareInterface => Capability::supported(),
            default => Capability::unsupported('not_count_aware'),
        };
        $listable = $transport instanceof ListableReceiverInterface;
        $list = match (true) {
            !$applicable => $notApplicable,
            $listable => Capability::supported(),
            default => Capability::unsupported('not_listable'),
        };
        $payload = match (true) {
            !$list->isSupported() => $list,
            !$this->allowPayloadView => Capability::disabled('payload_view_disabled'),
            default => Capability::supported(),
        };

        return new TransportInfo(
            $name,
            true,
            null,
            NativeTransportIntrospection::shortClass($transport),
            $category,
            $failure,
            $mapping,
            $this->failureMap[$name] ?? null,
            $outboxFor,
            $this->outboxes[$name] ?? null,
            match ($class) {
                NativeTransportIntrospection::DOCTRINE => 'doctrine_available',
                NativeTransportIntrospection::REDIS => 'redis_group_lag',
                NativeTransportIntrospection::AMQP => 'amqp_ready',
                NativeTransportIntrospection::IN_MEMORY => 'in_memory_process',
                default => $count->isSupported() ? 'native' : null,
            },
            $count,
            $list,
            $list,
            $payload,
            $this->retryCapability($transport, $failure, $applicable, $notApplicable),
            $this->removeCapability($name, $transport, $failure, $applicable, $notApplicable),
            $aliases,
            match ($class) {
                NativeTransportIntrospection::DOCTRINE => 'doctrine',
                NativeTransportIntrospection::REDIS => 'redis',
                default => null,
            },
        );
    }

    private function retryCapability(object $transport, bool $failure, bool $applicable, Capability $notApplicable): Capability
    {
        if (!$applicable) {
            return $notApplicable;
        }
        if (!$failure) {
            return Capability::notApplicable('not_a_failure_transport'); // Insight retries messages of failure transports
        }

        return $this->verifiedReceiver($transport, 'delete_after_ack');
    }

    private function removeCapability(string $name, object $transport, bool $failure, bool $applicable, Capability $notApplicable): Capability
    {
        if (!$applicable) {
            return $notApplicable;
        }
        $verified = match ($transport::class) {
            NativeTransportIntrospection::AMQP => Capability::unsupported('amqp_no_remove_by_id'),
            NativeTransportIntrospection::IN_MEMORY => Capability::notApplicable('process_local_transport'),
            default => $this->verifiedReceiver($transport, 'delete_after_reject'),
        };
        if (!$verified->isSupported() || $failure) {
            return $verified; // failure transports: capability and right, no opt-in
        }

        return ($this->removeOptIns[$name] ?? $this->allowRemove) ? $verified : Capability::disabled('remove_not_enabled');
    }

    /**
     * @param 'delete_after_ack'|'delete_after_reject' $redisOption the Redis option that makes the operation remove the entry
     */
    private function verifiedReceiver(object $transport, string $redisOption): Capability
    {
        if (!$transport instanceof ListableReceiverInterface || !\in_array($transport::class, self::VERIFIED_RECEIVERS, true)) {
            return Capability::unsupported('receiver_not_verified'); // membership not positively confirmable [tech-decisions/TD-058]
        }
        if (NativeTransportIntrospection::REDIS === $transport::class) {
            $deletion = NativeTransportIntrospection::redisDeletion($transport);
            if (null === $deletion) {
                return Capability::unsupported('redis_semantics_unknown');
            }
            if (!$deletion[$redisOption]) {
                // without deletion the entry stays in the stream and stays listed: the operation would not remove it
                return Capability::unsupported('redis_'.$redisOption.'_disabled');
            }
        }

        return Capability::supported();
    }
}
