<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Diagnostics;

use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Vivace\MessengerInsightBundle\Inbox\InboxDiagnostics;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;

/**
 * Capability report of the transport and serializer integrations for the Doctor command. Pure read model of compile-time
 * facts and process counters: it never sends, handles or
 * journalizes a message (no probe dispatch). A warning here is information, never a security boundary
 * [tech-decisions/TD-087].
 *
 * @internal
 */
final class IntegrationDiagnostics
{
    /** Known native serializer classes whose stamp handling Insight can describe [tech-decisions/TD-083]. */
    private const array KNOWN_SERIALIZERS = [PhpSerializer::class, Serializer::class, InteropSerializer::class];

    /**
     * @param array<string, array<string, string|bool>> $transports  effective policy per transport
     * @param array<string, ?string>                    $serializers application serializer class per transport
     */
    public function __construct(
        private readonly ?bool $identityStamps,
        private readonly InboxDiagnostics $inbox,
        private readonly array $transports,
        private readonly array $serializers,
        private readonly ?TransportDiagnostics $boundary = null,
        private readonly string $schedulerStatus = 'not_installed',
        private readonly ?SchedulerDiagnostics $scheduler = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        $transports = [];
        $accepting = [];
        foreach ($this->transports as $name => $policy) {
            $mode = (string) ($policy['stamp_mode'] ?? 'native');
            $class = $this->serializers[$name] ?? null;
            $transports[$name] = [
                'stamp_mode' => $mode,
                'accept_headers' => 'interop' === $mode && true === ($policy['accept_headers'] ?? false),
                'export_labels' => 'interop' === $mode && true === ($policy['export_labels'] ?? false),
                'import_labels' => 'interop' === $mode && true === ($policy['import_labels'] ?? false),
                'export_tags' => 'interop' === $mode && true === ($policy['export_tags'] ?? false),
                'import_tags' => 'interop' === $mode && true === ($policy['import_tags'] ?? false),
                'serializer' => $class,
                // native transports keep the application's serializer: an unknown one gets no policy guarantee
                'serializer_known' => null !== $class && \in_array($class, self::KNOWN_SERIALIZERS, true),
            ];
            if ('interop' === $mode) {
                $accepting[] = $transports[$name]['accept_headers'];
            }
        }

        return [
            'identity_stamps' => [
                'enabled' => $this->identityStamps,
                // without native ids flows are available only as far as ids exist; the native inbox requires them
                'flows' => true === $this->identityStamps ? 'available' : 'limited',
            ],
            'inbox' => [
                'status' => $this->inbox->status,
                'transports' => $this->inbox->transports,
                'duplicates_observed' => $this->inbox->duplicatesObserved,
                'unbound_observations' => $this->inbox->unboundObservations,
                'without_delivery' => $this->inbox->withoutDelivery,
                'observation_failures' => $this->inbox->observationFailures,
            ],
            'transports' => $transports,
            // interop transports with different header acceptance: separate InteropSerializer copies keep them apart
            // [tech-decisions/TD-078]; the warning is no security boundary
            'mixed_trust' => \count(array_unique($accepting)) > 1,
            'boundary' => null === $this->boundary ? [] : [
                'ignored_headers' => $this->boundary->ignoredHeaders,
                'headers_removed' => $this->boundary->headersRemoved,
                'stamps_removed' => $this->boundary->stampsRemoved,
                'redacted_for_transport' => $this->boundary->redactedForTransport,
                'dropped_for_transport' => $this->boundary->droppedForTransport,
                'reserved_tags_rejected' => $this->boundary->reservedTagsRejected,
                'export_failures' => $this->boundary->exportFailures,
                'nested_cycles_rejected' => $this->boundary->nestedCyclesRejected,
            ],
            // available, not_installed, inactive (no active native scheduler) or disabled
            'scheduler' => null === $this->scheduler ? ['status' => 'available' === $this->schedulerStatus ? 'inactive' : $this->schedulerStatus] : $this->scheduler->report(),
            'observation_limits' => [
                'interop_values_unauthenticated',
                'enqueue_time_is_no_broker_acknowledgment',
                'none_breaks_trace_and_attempt',
                'interop_first_send_drops_unmapped_stamps',
                'inbox_skip_detection_depends_on_internal_locator_wiring',
            ],
        ];
    }
}
