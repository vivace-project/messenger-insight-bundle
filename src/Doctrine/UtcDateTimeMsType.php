<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;

/**
 * Insight-only DBAL type: UTC DateTimeImmutable with milliseconds. Writes "Y-m-d H:i:s.v" in UTC and
 * reads with or without fraction as UTC. The SQL declaration is the platform's ordinary DATETIME declaration so the
 * schema comparator sees no difference; the physical precision DATETIME(3) on MySQL/MariaDB comes from the schema
 * listener (column definition, ignored by the comparator) and is checked by the physical schema inspector
 * [tech-decisions/TD-021].
 * Registered under its own name: the application's date types stay untouched.
 */
final class UtcDateTimeMsType extends Type
{
    public const string NAME = 'vivace_insight_datetime_ms';
    private const string FORMAT = 'Y-m-d H:i:s.v';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getDateTimeTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
        }
        throw InvalidType::new($value, self::NAME, ['null', \DateTimeInterface::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
        }
        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, self::NAME);
        }
        $utc = new \DateTimeZone('UTC');
        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, $utc);
            if (false !== $date) {
                return $date;
            }
        }
        throw ValueNotConvertible::new($value, self::NAME);
    }
}
