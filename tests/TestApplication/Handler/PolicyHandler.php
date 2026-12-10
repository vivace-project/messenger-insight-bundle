<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Handler;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ChildMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AttemptCounter;

final readonly class PolicyHandler
{
    public function __construct(
        #[Autowire('%mi_test.state_dir%')] private string $stateDir,
        #[Autowire(service: 'doctrine.dbal.default_connection')] private Connection $business,
        #[Autowire(service: 'messenger.bus.default')] private MessageBusInterface $bus,
    ) {
    }

    #[AsMessageHandler]
    public function conditional(\Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ConditionalInboxMessage $message): string
    {
        (new AttemptCounter($this->stateDir))->increment('runs:'.$message->id);

        return 'ok';
    }

    #[AsMessageHandler]
    public function fullyUntracked(\Vivace\MessengerInsightBundle\Tests\TestApplication\Message\FullyUntrackedInboxMessage $message): string
    {
        (new AttemptCounter($this->stateDir))->increment('runs:'.$message->id);

        return 'ok';
    }

    #[AsMessageHandler]
    public function __invoke(PolicyMessage $message): string
    {
        if ($message->sleepMs > 0) {
            usleep($message->sleepMs * 1000);
        }
        if ($message->writeBusinessRow) {
            $this->business->insert('business_row', ['id' => $message->id]);
        }
        if ($message->dispatchChild) {
            $this->bus->dispatch(new ChildMessage($message->id.'-child'));
        }
        (new AttemptCounter($this->stateDir))->increment('runs:'.$message->id);
        if ((new AttemptCounter($this->stateDir))->increment('policy:'.$message->id) <= $message->failTimes) {
            throw new \DomainException('policy handler failure for '.$message->id);
        }

        return 'ok:'.$message->id;
    }
}
