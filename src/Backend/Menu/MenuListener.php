<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Menu;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Vivace\AdminBundle\Event\ConfigureMenuEvent;
use Vivace\MessengerInsightBundle\Backend\BackendIntegration;

/**
 * Removes the menu entries of integrations that are not active (transports, workers, schedules): a missing
 * integration has no misleading entry. Rights hide entries through the admin's own role check of the dashboard group.
 * The pages below an entry (a transport, a message, the confirmation of an action) keep their entry marked.
 *
 * @internal
 */
final class MenuListener implements EventSubscriberInterface
{
    /** pages below an entry: their route marks the entry as current */
    private const array SUBPAGES = [
        'menu.transports' => ['transport', 'message', 'message_action'],
        'menu.schedules' => ['schedule_action'],
    ];

    /** @var list<string> labels of the entries of inactive integrations */
    private readonly array $inactive;

    public function __construct(?object $transports, ?object $workers, ?object $schedules)
    {
        $this->inactive = array_keys(array_filter(['menu.transports' => null === $transports, 'menu.workers' => null === $workers, 'menu.schedules' => null === $schedules]));
    }

    public static function getSubscribedEvents(): array
    {
        return [ConfigureMenuEvent::SIDEBAR => 'configure'];
    }

    public function configure(ConfigureMenuEvent $event): void
    {
        foreach ($event->getMenu()->getChildren() as $group) {
            foreach ($this->inactive as $label) {
                if (null !== $group->getChild($label)) {
                    $group->removeChild($label);
                }
            }
            foreach (self::SUBPAGES as $label => $names) {
                $item = $group->getChild($label);
                if (null === $item) {
                    continue;
                }
                $routes = $item->getExtra('routes', []);
                \assert(\is_array($routes));
                foreach ($names as $name) {
                    $routes[] = ['route' => BackendIntegration::ROUTE_PREFIX.$name];
                }
                $item->setExtra('routes', $routes);
            }
        }
    }
}
