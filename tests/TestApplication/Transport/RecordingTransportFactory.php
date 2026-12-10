<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Transport;

use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * DSN mi-recording://<name> (tests only).
 *
 * @implements TransportFactoryInterface<RecordingTransport>
 */
final class RecordingTransportFactory implements TransportFactoryInterface
{
    /**
     * @param array<mixed> $options
     */
    public function createTransport(#[\SensitiveParameter] string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        $parts = explode('?', substr($dsn, \strlen('mi-recording://')), 2);
        parse_str($parts[1] ?? '', $query);

        return new RecordingTransport($parts[0], (int) ($query['fail_get'] ?? 0), (int) ($query['deliver'] ?? 0));
    }

    /**
     * @param array<mixed> $options
     */
    public function supports(#[\SensitiveParameter] string $dsn, array $options): bool
    {
        return str_starts_with($dsn, 'mi-recording://');
    }
}
