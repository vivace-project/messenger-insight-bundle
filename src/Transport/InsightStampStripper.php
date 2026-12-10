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
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Inner serializer of the transport-specific InteropSerializer copy: Insight metadata of an interop
 * transport exists only as x-insight-* headers. Whatever serializer the application uses inside its InteropSerializer
 * (stamp headers or a PHP body), it never encodes an Insight stamp and every Insight stamp it decodes is removed,
 * so that the native InteropSerializer only adds the stamps of the Insight header mapper (it skips mapped stamps of a
 * class that the inner decoding produced already).
 *
 * @internal
 */
final class InsightStampStripper implements SerializerInterface
{
    public function __construct(
        private readonly SerializerInterface $inner,
        private readonly ?TransportDiagnostics $diagnostics = null,
    ) {
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode(InsightHeaders::withoutInsightStamps($envelope));
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $envelope = $this->inner->decode($encodedEnvelope);
        try {
            $clean = InsightHeaders::withoutInsightStamps($envelope);
        } catch (NestedEnvelopeCycleException $e) {
            return StampPolicySerializer::cycleRejected($encodedEnvelope, $e, $this->diagnostics);
        }
        if (null !== $this->diagnostics) {
            $removed = InsightHeaders::stampCount($envelope) - InsightHeaders::stampCount($clean);
            $this->diagnostics->stampsRemoved += max(0, $removed);
        }

        return $clean;
    }
}
