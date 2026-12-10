<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Vivace\MessengerInsightBundle\Stamp\InsightStampInterface;

/**
 * Recognizes Insight-owned headers of an encoded envelope:
 *  - native stamp headers "X-Message-Stamp-<class>" of Insight stamp classes: the native serializer would decode them
 *    into Insight stamps. PHP class names are case-insensitive and may carry a leading backslash, so the class part is
 *    compared case-insensitively against the Insight namespace; other classes count only when they are already
 *    loaded and implement InsightStampInterface (no autoloading of class names taken from a received header);
 *  - the interop headers x-insight-* (case-insensitive).
 * Native and foreign headers are never touched.
 *
 * @internal
 */
final class InsightHeaders
{
    public const string STAMP_HEADER_PREFIX = 'X-Message-Stamp-';
    public const string INTEROP_PREFIX = 'x-insight-';
    private const string NAMESPACE = 'vivace\\messengerinsightbundle\\';

    public static function isInsightStampHeader(int|string $name): bool
    {
        $name = (string) $name;
        if (0 !== strncasecmp($name, self::STAMP_HEADER_PREFIX, \strlen(self::STAMP_HEADER_PREFIX))) {
            return false;
        }
        $class = ltrim(trim(substr($name, \strlen(self::STAMP_HEADER_PREFIX))), '\\');
        if (str_starts_with(strtolower($class), self::NAMESPACE)) {
            return true;
        }

        return '' !== $class && class_exists($class, false) && is_a($class, InsightStampInterface::class, true);
    }

    /**
     * Number of transportable Insight stamps of the envelope (NonSendable local stamps never cross a transport).
     */
    public static function stampCount(\Symfony\Component\Messenger\Envelope $envelope): int
    {
        $count = 0;
        foreach ($envelope->all() as $stamps) {
            foreach ($stamps as $stamp) {
                $count += $stamp instanceof InsightStampInterface && !$stamp instanceof \Symfony\Component\Messenger\Stamp\NonSendableStampInterface ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * The envelope without Insight stamps, also inside the envelopes nested in native chain and on-failure stamps (at
     * every depth).
     *
     * @throws NestedEnvelopeCycleException
     */
    public static function withoutInsightStamps(\Symfony\Component\Messenger\Envelope $envelope): \Symfony\Component\Messenger\Envelope
    {
        $strip = static fn (\Symfony\Component\Messenger\Envelope $e): \Symfony\Component\Messenger\Envelope => $e->withoutStampsOfType(InsightStampInterface::class);

        return $strip(NestedEnvelopes::map($envelope, $strip));
    }

    public static function isInteropHeader(int|string $name): bool
    {
        return 0 === strncasecmp((string) $name, self::INTEROP_PREFIX, \strlen(self::INTEROP_PREFIX));
    }

    /**
     * @param array<string, string> $headers headers of an encoded envelope
     *
     * @return array{0: array<string, string>, 1: int} the headers without Insight stamp headers (and, with
     *                                                 $interopToo, without x-insight-* headers) and the number removed
     */
    public static function strip(array $headers, bool $interopToo): array
    {
        $removed = 0;
        foreach (array_keys($headers) as $name) {
            if (self::isInsightStampHeader($name) || ($interopToo && self::isInteropHeader($name))) {
                unset($headers[$name]);
                ++$removed;
            }
        }

        return [$headers, $removed];
    }
}
