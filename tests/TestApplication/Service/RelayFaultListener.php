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
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Simulated failure of an outbox relay (forwarding into the target transport) while the marker file exists.
 */
final class RelayFaultListener
{
    public function __construct(#[Autowire('%mi_test.state_dir%')] private readonly string $stateDir)
    {
    }

    #[AsEventListener(priority: -100)]
    public function onSend(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();
        if (null !== $envelope->last(ReceivedStamp::class) && null !== $envelope->last(OutboxStamp::class) && is_file($this->stateDir.'/fault-relay')) {
            throw new \RuntimeException('simulated relay failure');
        }
    }
}
