<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeSecondType;

/**
 * Insight DBAL types for connections that tests build without DoctrineBundle (the bundle registers them through the
 * DoctrineBundle configuration): DBAL 4.6+ through the type provider of the configuration, the lower supported
 * versions (4.3-4.5) through the static registry, which DBAL 4.6 deprecates.
 */
final class DbalTypes
{
    private const TYPES = ['uuid' => UuidType::class, UtcDateTimeMsType::NAME => UtcDateTimeMsType::class, UtcDateTimeSecondType::NAME => UtcDateTimeSecondType::class];

    public static function configuration(): Configuration
    {
        $configuration = new Configuration();
        if ((new \ReflectionClass($configuration))->hasMethod('getTypeProvider')) {
            $registry = $configuration->getTypeProvider();
            if ($registry instanceof TypeRegistry) {
                foreach (self::TYPES as $name => $class) {
                    if (!$registry->has($name)) {
                        $registry->register($name, $class);
                    }
                }
            }

            return $configuration;
        }
        foreach (self::TYPES as $name => $class) {
            if (!Type::hasType($name)) {
                Type::addType($name, $class);
            }
        }

        return $configuration;
    }
}
