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
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Application serializers Insight does not know: "opaque" (own format, no headers),
 * "selective" (keeps only the stamp classes it was told to) and "discarding" (drops every stamp). The none policy works
 * on the envelope around them, never replaces them.
 */
final class ForeignSerializers implements SerializerInterface
{
    private readonly PhpSerializer $php;

    /**
     * @param list<class-string<StampInterface>> $keep stamp classes the selective variant keeps
     */
    public function __construct(private readonly string $variant, private readonly array $keep = [])
    {
        $this->php = new PhpSerializer();
    }

    public function encode(Envelope $envelope): array
    {
        $kept = match ($this->variant) {
            'discarding' => new Envelope($envelope->getMessage()),
            'selective' => new Envelope($envelope->getMessage(), array_merge(...array_values(array_intersect_key($envelope->all(), array_flip($this->keep))))),
            default => $envelope,
        };
        $encoded = $this->php->encode($kept);

        return 'opaque' === $this->variant ? ['body' => base64_encode($encoded['body'])] : $encoded;
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if ('opaque' === $this->variant) {
            $encodedEnvelope = ['body' => (string) base64_decode($encodedEnvelope['body'], true)];
        }

        return $this->php->decode($encodedEnvelope);
    }
}
