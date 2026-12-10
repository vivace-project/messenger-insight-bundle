<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('vivace_messenger_insight', [
        'application_version' => 'test-1.0',
        'journal' => ['circuit_breaker' => ['cooldown' => 30]],
    ]);
};
