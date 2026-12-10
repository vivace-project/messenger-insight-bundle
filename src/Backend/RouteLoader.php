<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route loader of the backend pages, fragments and actions (type "vivace_messenger_insight"): the routes exist only
 * while the backend is active; with admin.enabled false, the kill switch or missing bundles the import stays valid and
 * yields no route (404 instead of a dangling controller).
 *
 *     $routes->import('.', 'vivace_messenger_insight')->prefix('/admin');
 *
 * @internal
 */
final class RouteLoader extends Loader
{
    public const string TYPE = 'vivace_messenger_insight';

    public function __construct(private readonly bool $active)
    {
        parent::__construct();
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if (!$this->active) {
            return new RouteCollection();
        }
        $routes = $this->import(\dirname(__DIR__, 2).'/config/routes.php');
        \assert($routes instanceof RouteCollection);

        return $routes;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return self::TYPE === $type;
    }
}
