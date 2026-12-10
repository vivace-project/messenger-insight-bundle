<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Capture;

/**
 * Class names for the journal: PHP names anonymous classes "Parent@anonymous\0/path/file.php:12$0". The part after the
 * NUL byte (file path and position) is never journalized (paths are redacted).
 *
 * @internal
 */
final class ClassName
{
    public static function of(object $object): string
    {
        return self::display($object::class);
    }

    public static function display(string $class): string
    {
        $nul = strpos($class, "\0");

        return false === $nul ? $class : substr($class, 0, $nul);
    }
}
