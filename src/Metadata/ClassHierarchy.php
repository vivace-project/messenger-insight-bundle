<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Metadata;

/**
 * Deterministic attribute lookup order: the class, its parents (nearest first), then its interfaces in
 * reflection order.
 *
 * @internal
 */
final class ClassHierarchy
{
    /**
     * @param class-string $class
     *
     * @return list<\ReflectionClass<object>>
     */
    public static function of(string $class): array
    {
        $reflection = new \ReflectionClass($class);
        $result = [$reflection];
        for ($parent = $reflection->getParentClass(); false !== $parent; $parent = $parent->getParentClass()) {
            $result[] = $parent;
        }
        foreach ($reflection->getInterfaces() as $interface) {
            $result[] = $interface;
        }

        return $result;
    }
}
