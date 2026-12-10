<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Vivace\MessengerInsightBundle\Tests\TestApplication\Kernel;

// PHPStan Doctrine extension: the mapped entities are written by the ORM (no "never written" false positives).
require __DIR__.'/../vendor/autoload.php';

$kernel = new Kernel('test', false, ['token' => 'phpstan']);
$kernel->boot();

$registry = $kernel->getContainer()->get('doctrine');
assert($registry instanceof Doctrine\Persistence\ManagerRegistry);

return $registry->getManager();
