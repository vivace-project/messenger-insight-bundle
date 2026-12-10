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
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\BoundaryMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ChildMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\FanOutMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\MultiHandlerMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PlainSyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncTransportMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\UntrackedAsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AttemptCounter;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\SyncFailureProbe;

final readonly class TestHandlers
{
    public function __construct(
        #[Autowire('%mi_test.state_dir%')] private string $stateDir,
        #[Autowire(service: 'doctrine.dbal.default_connection')] private Connection $business,
        #[Autowire(service: 'messenger.bus.default')] private MessageBusInterface $bus,
    ) {
    }

    #[AsMessageHandler]
    public function async(AsyncMessage $message): string
    {
        if ($message->sleepMs > 0) {
            usleep($message->sleepMs * 1000);
        }
        if ($message->writeBusinessRow) {
            // the table comes from the test schema setup: DDL inside the handler would implicitly commit the business
            // transaction on MySQL/MariaDB ("There is no active transaction")
            $this->business->insert('business_row', ['id' => $message->id]);
        }
        if ($message->dispatchChild) {
            $this->bus->dispatch(new ChildMessage($message->id.'-child'));
        }
        if ('handler' === $message->failure && (new AttemptCounter($this->stateDir))->increment('handler:'.$message->id) <= $message->failTimes) {
            throw new \DomainException('handler failure for '.$message->id.' SECRET-handler');
        }

        return 'ok:'.$message->id;
    }

    #[AsMessageHandler]
    public function first(MultiHandlerMessage $message): string
    {
        return 'first';
    }

    #[AsMessageHandler]
    public function second(MultiHandlerMessage $message): string
    {
        if ($message->secondFails) {
            throw new \LogicException('second handler failed');
        }

        return 'second';
    }

    /**
     * @return array<string, mixed>
     */
    #[AsMessageHandler]
    public function capture(CaptureMessage $message): array
    {
        if ($message->fail) {
            throw new \RuntimeException('capture failed SECRET-capture in /srv/app/SECRET-path.php');
        }

        return ['status' => 'done', 'secret' => 'SECRET-result', 'data' => $message->data];
    }

    #[AsMessageHandler]
    public function fanOut(FanOutMessage $message): void
    {
    }

    #[AsMessageHandler]
    public function syncTransport(SyncTransportMessage $message): void
    {
        if ((new AttemptCounter($this->stateDir))->increment('sync-transport:'.$message->id) <= $message->failTimes) {
            throw new \RuntimeException('sync transport failure');
        }
    }

    #[AsMessageHandler]
    public function sync(SyncMessage $message): void
    {
        if ($message->dispatchChild) {
            $this->bus->dispatch(new ChildMessage($message->id.'-child', $message->childFails));
        }
        if ($message->fail) {
            SyncFailureProbe::$last = new \RuntimeException('sync failure');

            throw SyncFailureProbe::$last; // identity check: the caller must receive exactly this instance
        }
    }

    /**
     * @return array{echo: array<mixed>}
     */
    #[AsMessageHandler]
    public function boundary(BoundaryMessage $message): array
    {
        if (null !== $message->failure) {
            throw new \RuntimeException($message->failure);
        }

        return ['echo' => $message->data];
    }

    #[AsMessageHandler]
    public function child(ChildMessage $message): void
    {
        if ($message->fail) {
            throw new \RuntimeException('child failure');
        }
    }

    #[AsMessageHandler]
    public function plain(PlainSyncMessage $message): void
    {
    }

    #[AsMessageHandler]
    public function untracked(UntrackedAsyncMessage $message): void
    {
    }
}
