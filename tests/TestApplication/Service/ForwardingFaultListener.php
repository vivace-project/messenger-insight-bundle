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
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Test-internal fault injection: a failing native forwarding. With the file "fault-retry-forwarding"
 * in the state directory the failed-event chain throws before the native retry listener (priority 100) sends the retry
 * copy; with "fault-failure-forwarding" it throws after the retry decision and before the failure transport listener
 * (priority -100). Like a throwing native send, the exception leaves the worker.
 */
final class ForwardingFaultListener implements EventSubscriberInterface
{
    public function __construct(#[Autowire('%mi_test.state_dir%')] private readonly string $stateDir)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => [['beforeRetry', 150], ['beforeFailureTransport', -50]]];
    }

    public function beforeRetry(WorkerMessageFailedEvent $event): void
    {
        if (is_file($this->stateDir.'/fault-retry-forwarding')) {
            throw new \RuntimeException('simulated retry forwarding failure');
        }
    }

    public function beforeFailureTransport(WorkerMessageFailedEvent $event): void
    {
        if (!$event->willRetry() && is_file($this->stateDir.'/fault-failure-forwarding')) {
            throw new \RuntimeException('simulated failure transport forwarding failure');
        }
    }
}
