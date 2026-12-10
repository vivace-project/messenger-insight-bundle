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
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Canonical native message ids: only the exact canonical spelling of the transport's native id format
 * is accepted, alternative spellings are refused instead of normalized (the native Doctrine find() would accept "007"
 * for 7 and a Redis XRANGE "5" would match "5-3"). The stored id of a loaded envelope must equal the requested id.
 *
 * @internal
 */
final class MessageIds
{
    private const string BIGINT_MAX = '9223372036854775807';

    public static function isCanonical(?string $format, string $id): bool
    {
        return match ($format) {
            // autoincrement BIGINT: decimal without sign and leading zeros, within the signed 64 bit range
            'doctrine' => 1 === preg_match('/^[1-9][0-9]{0,18}$/D', $id) && (\strlen($id) < 19 || strcmp($id, self::BIGINT_MAX) <= 0),
            // stream entry id "<ms>-<seq>", each part decimal without leading zeros
            'redis' => 1 === preg_match('/^(0|[1-9][0-9]{0,19})-(0|[1-9][0-9]{0,19})$/D', $id),
            default => false,
        };
    }

    /**
     * A message that was not reliably decoded: the native decoding failure message, an object
     * of a missing class (PhpSerializer with accepted incomplete classes, e.g. FailedMessageRepository::find()) or the
     * native MessageDecodingFailedStamp. Never retried, never shown with an invented class.
     */
    public static function undecodable(Envelope $envelope): bool
    {
        $message = $envelope->getMessage();

        return $message instanceof MessageDecodingFailedException || $message instanceof \__PHP_Incomplete_Class || null !== $envelope->last(MessageDecodingFailedStamp::class);
    }

    /**
     * The native id stored with a loaded envelope as string, null when absent or not scalar.
     */
    public static function stored(Envelope $envelope): ?string
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        return \is_int($id) || \is_string($id) ? (string) $id : null;
    }
}
