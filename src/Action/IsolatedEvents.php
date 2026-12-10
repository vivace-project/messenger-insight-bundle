<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Listener isolation of the public action events: every listener runs in its own try/catch; a failing listener neither
 * repeats the mutation nor changes the result or the audit, and the other listeners still run. Best effort.
 *
 * @internal
 */
final class IsolatedEvents
{
    public function __construct(
        private readonly ?EventDispatcherInterface $dispatcher,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function dispatch(object $event): void
    {
        if (null === $this->dispatcher) {
            return;
        }
        try {
            $listeners = $this->dispatcher->getListeners($event::class);
        } catch (\Throwable) {
            return;
        }
        foreach ($listeners as $listener) {
            try {
                $listener($event, $event::class, $this->dispatcher);
            } catch (\Throwable $e) {
                try {
                    $this->logger?->error('Messenger Insight action event listener failed.', ['event' => $event::class, 'error_category' => $e::class]);
                } catch (\Throwable) {
                }
            }
        }
    }
}
