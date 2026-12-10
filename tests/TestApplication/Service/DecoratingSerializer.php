<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Review R6: an application decorator of a serializer (e.g. encryption or validation).
 */
final class DecoratingSerializer implements SerializerInterface
{
    public function __construct(private readonly SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        return $this->inner->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }
}
