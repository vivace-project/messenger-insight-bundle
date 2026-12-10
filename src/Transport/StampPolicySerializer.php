<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Stamp policy of ONE explicitly configured transport, set by the
 * StampPolicyPass around the transport's own serializer, inside the native signing and claim-check serializers: on
 * encode the Insight stamps are gone before anything is serialized or signed, on decode the native signature is
 * verified on the unchanged data before this policy filters (no signed data is changed before its verification).
 *  - "none" (strict): no Insight stamp and no Insight header crosses this boundary in either direction,
 *    regardless of retry, failure, relay or redispatch stamps; native and foreign stamps and headers stay untouched;
 *  - "interop": the inner serializer is a transport-specific copy of the native InteropSerializer (Insight metadata
 *    only through the x-insight-* header mapper). Insight stamp headers are removed outgoing and, before the native
 *    decoding interprets them, incoming (a native retry header proves no trusted origin). With tracking active
 *    the queue time is refined to this transport's encode time (not a broker acknowledgment).
 * "native" transports are never decorated. Each sender of a fan-out encodes with its own serializer: a policy never
 * changes another branch or the original envelope (envelopes are immutable).
 *
 * @internal
 */
final class StampPolicySerializer implements SerializerInterface
{
    public function __construct(
        private readonly SerializerInterface $inner,
        private readonly string $mode,
        private readonly bool $enqueueAtEncode = false,
        private readonly ?TransportDiagnostics $diagnostics = null,
    ) {
        if ('none' !== $mode && 'interop' !== $mode) {
            throw new \InvalidArgumentException(\sprintf('The stamp policy serializer decorates "none" and "interop" transports only, "%s" given.', $mode));
        }
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function encode(Envelope $envelope): array
    {
        if ('none' === $this->mode) {
            $clean = InsightHeaders::withoutInsightStamps($envelope);
            $this->countStamps($envelope, $clean);

            $encoded = $this->inner->encode($clean);
            if (\is_array($encoded['headers'] ?? null)) {
                $encoded['headers'] = $this->strip($encoded['headers'], true);
            }

            return $encoded;
        }
        if ($this->enqueueAtEncode && null !== $envelope->last(EnqueueStamp::class)) {
            try {
                $envelope = $envelope->withoutAll(EnqueueStamp::class)->with(new EnqueueStamp(Time::nowMs()));
            } catch (\Throwable) {
                // the send-time value stays
            }
        }

        $encoded = $this->inner->encode($envelope);
        if (\is_array($encoded['headers'] ?? null)) {
            $encoded['headers'] = $this->strip($encoded['headers'], false);
        }

        return $encoded;
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if (\is_array($encodedEnvelope['headers'] ?? null)) {
            // before any native decoding interprets them [tech-decisions/TD-087]; a native retry header proves no
            // trusted origin.
            // Damaged headers that are no array are left to the native decoding (never a TypeError)
            $encodedEnvelope['headers'] = $this->strip($encodedEnvelope['headers'], 'none' === $this->mode);
        }
        $envelope = $this->inner->decode($encodedEnvelope);
        if ('none' !== $this->mode) {
            return $envelope; // the interop copy removes decoded Insight stamps itself (InsightStampStripper)
        }
        try {
            $clean = InsightHeaders::withoutInsightStamps($envelope);
        } catch (NestedEnvelopeCycleException $e) {
            return self::cycleRejected($encodedEnvelope, $e, $this->diagnostics);
        }
        $this->countStamps($envelope, $clean);

        return $clean;
    }

    /**
     * A decoded envelope that contains itself (manipulated deserialization) is handled like any undecodable message by
     * the native failure handling; nothing of it passes unfiltered.
     *
     * @param array<mixed> $encodedEnvelope
     */
    public static function cycleRejected(array $encodedEnvelope, NestedEnvelopeCycleException $e, ?TransportDiagnostics $diagnostics): Envelope
    {
        if (null !== $diagnostics) {
            ++$diagnostics->nestedCyclesRejected;
        }

        return MessageDecodingFailedException::wrap($encodedEnvelope, 'Messenger Insight rejected an envelope whose nested envelopes contain themselves.', 0, $e);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private function strip(array $headers, bool $interopToo): array
    {
        [$headers, $removed] = InsightHeaders::strip($headers, $interopToo);
        if ($removed > 0 && null !== $this->diagnostics) {
            $this->diagnostics->headersRemoved += $removed;
        }

        return $headers;
    }

    private function countStamps(Envelope $before, Envelope $after): void
    {
        if (null === $this->diagnostics) {
            return;
        }
        $removed = InsightHeaders::stampCount($before) - InsightHeaders::stampCount($after);
        if ($removed > 0) {
            $this->diagnostics->stampsRemoved += $removed;
        }
    }
}
