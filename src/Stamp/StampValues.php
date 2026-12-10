<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

use Symfony\Component\Uid\Uuid;

/**
 * Input validation for the explicit stamp serialization [tech-decisions/TD-081]: missing optional fields get defaults,
 * invalid
 * values become null/defaults, unknown fields are ignored. Never throws, so a changed or foreign representation can
 * never make an envelope undecodable.
 *
 * @internal
 */
final class StampValues
{
    /**
     * Technical maximum of a native attempt number: the journal column attempt INT (signed 32 bit on MySQL/MariaDB).
     * Not a business limit; PHP integers are 64 bit, so the increment below cannot overflow.
     */
    public const int MAX_ATTEMPT = 2_147_483_647;
    /**
     * Defensive import range of the interop header x-insight-attempt (header import). Only for that
     * import, never for native stamps or the internal counting.
     */
    public const int INTEROP_IMPORT_MAX_ATTEMPT = 999_999_999;
    /** 9999-12-31T23:59:59.999Z: the DATETIME range of MySQL/MariaDB; later values are unknown. */
    public const int MAX_MS = 253_402_300_799_999;

    public static function uuid(mixed $value): ?string
    {
        return \is_string($value) && Uuid::isValid($value) ? strtolower($value) : null;
    }

    public static function attempt(mixed $value): ?int
    {
        return \is_int($value) && $value >= 1 && $value <= self::MAX_ATTEMPT ? $value : null;
    }

    /**
     * Next business attempt after the last valid one; null when it is not representable (above MAX_ATTEMPT): no
     * saturation and no invented number, the execution is journalized with attempt null [tech-decisions/TD-030].
     */
    public static function nextAttempt(int $previous): ?int
    {
        return $previous >= 0 && $previous < self::MAX_ATTEMPT ? $previous + 1 : null;
    }

    public static function unixMs(mixed $value): ?int
    {
        return \is_int($value) && $value > 0 && $value <= self::MAX_MS ? $value : null;
    }

    public static function bool(mixed $value, bool $default): bool
    {
        return \is_bool($value) ? $value : $default;
    }

    public static function string(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }
}
