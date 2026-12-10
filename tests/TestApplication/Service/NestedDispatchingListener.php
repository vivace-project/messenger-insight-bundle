<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Vivace\MessengerInsightBundle\Event\ExecutionRecordedEvent;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;

/**
 * Test-internal: with the file "listener-dispatches" in the state directory an ExecutionRecordedEvent
 * listener starts one nested synchronous dispatch (once per process).
 */
final class NestedDispatchingListener
{
    private bool $done = false;

    public function __construct(
        #[Autowire('%mi_test.state_dir%')] private readonly string $stateDir,
        #[Autowire(service: 'messenger.bus.default')] private readonly MessageBusInterface $bus,
    ) {
    }

    #[AsEventListener(priority: -10)]
    public function onRecorded(ExecutionRecordedEvent $event): void
    {
        if ($this->done || !is_file($this->stateDir.'/listener-dispatches')) {
            return;
        }
        $this->done = true;
        $this->bus->dispatch(new SyncMessage('dispatched-by-listener'));
    }
}
