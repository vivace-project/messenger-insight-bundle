<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

/**
 * Durations of the configuration and the commands: 15s, 5min, 2h, 14d, 2w or 3m (a month is 30 days; minutes are
 * "min", never "m").
 *
 * @internal
 */
final class Duration
{
    private const array UNITS = ['s' => 1, 'min' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800, 'm' => 2592000];

    /**
     * Seconds of the duration; null when the value is no duration.
     */
    public static function seconds(string $value): ?int
    {
        if (1 !== preg_match('/^(\d{1,9})(s|min|h|d|w|m)$/D', $value, $m)) {
            return null;
        }

        return (int) $m[1] * self::UNITS[$m[2]];
    }
}
