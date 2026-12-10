<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

require dirname(__DIR__).'/vendor/autoload.php';

// a non-UTC default time zone makes UTC conversion errors visible
date_default_timezone_set('Europe/Zurich');

// Doctrine reports each deprecation only once per process: without deduplication a deprecated call in own code is
// still attributed when a dependency triggered the same deprecation earlier
if (class_exists(Doctrine\Deprecations\Deprecation::class)) {
    Doctrine\Deprecations\Deprecation::enableWithTriggerError();
    Doctrine\Deprecations\Deprecation::withoutDeduplication();
}
