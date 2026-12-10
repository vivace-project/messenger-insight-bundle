<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

/**
 * UTC wall-clock helpers in Unix milliseconds. Durations use hrtime() (monotonic) elsewhere.
 *
 * @internal
 */
final class Time
{
    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    public static function fromMs(int $ms): \DateTimeImmutable
    {
        $seconds = intdiv($ms, 1000);
        $millis = $ms - $seconds * 1000;
        if ($millis < 0) {
            --$seconds;
            $millis += 1000;
        }

        return \DateTimeImmutable::createFromFormat('U.u', \sprintf('%d.%03d000', $seconds, $millis), new \DateTimeZone('UTC'))
            ?: new \DateTimeImmutable('@'.$seconds);
    }

    public static function toMs(\DateTimeImmutable $date): int
    {
        return (int) $date->format('Uv');
    }

    public static function now(): \DateTimeImmutable
    {
        return self::fromMs(self::nowMs());
    }
}
