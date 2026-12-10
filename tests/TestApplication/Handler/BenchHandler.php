<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Handler;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\BenchMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;

#[AsMessageHandler]
final class BenchHandler
{
    public function __construct(
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire(service: 'messenger.bus.default')] private readonly \Symfony\Component\Messenger\MessageBusInterface $bus,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function __invoke(BenchMessage $message): ?array
    {
        if ($message->nested) {
            $this->bus->dispatch(new SyncMessage('bench-nested-'.$message->sequence)); // tracked synchronous child
        }
        if ($message->fail) {
            throw new \RuntimeException('bench failure '.$message->sequence);
        }

        return $message->resultBytes > 0 ? ['sequence' => $message->sequence, 'blob' => str_repeat('r', $message->resultBytes)] : null;
    }
}
