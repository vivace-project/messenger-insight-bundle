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
 * Insight-only DBAL type for the deliberately second-precise resume_at: UTC, DATETIME without
 * fraction. A fraction is rounded UP to the next full second when written (a pause never ends earlier than requested).
 */
final class UtcDateTimeSecondType extends Type
{
    public const string NAME = 'vivace_insight_datetime_s';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getDateTimeTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!$value instanceof \DateTimeInterface) {
            throw InvalidType::new($value, self::NAME, ['null', \DateTimeInterface::class]);
        }

        return self::roundUp($value)->format('Y-m-d H:i:s');
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return self::roundUp($value);
        }
        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, self::NAME);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($value, 0, 19), new \DateTimeZone('UTC'));
        if (false === $date) {
            throw ValueNotConvertible::new($value, self::NAME);
        }

        return $date;
    }

    public static function roundUp(\DateTimeInterface $value): \DateTimeImmutable
    {
        $utc = \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
        $whole = $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'));

        return '000000' === $utc->format('u') ? $whole : $whole->modify('+1 second');
    }
}
