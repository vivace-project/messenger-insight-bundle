<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

use Doctrine\DBAL\Connection as DbalConnection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Contracts\Service\ResetInterface;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;

/**
 * Enforcement of the sender safety at the actual integration point: the native SendMessageMiddleware
 * dispatches SendMessageToTransportsEvent with the complete selected sender list before the first send. For a dispatch
 * of an Insight action (local ActionDispatchStamp) every sender is classified; an unsafe list throws before any sender
 * is called. Dynamically added senders after the routing pre-check are covered, because this is the list that is
 * actually used. The observation of each action dispatch is kept for MessageActions (validated list, Doctrine target
 * connections for the persistence check after the send, refusal of a synchronous handling by the guard middleware).
 * Other dispatches are untouched.
 *
 * @internal
 */
final class SenderGuard implements EventSubscriberInterface, ResetInterface
{
    /** @var array<string, array{allowed: bool, reason: string, senders: list<array{alias: string, class: string, kind: string}>, connections: list<DbalConnection>}> */
    private array $observed = [];
    /** @var array<string, true> */
    private array $synchronousRefusals = [];
    /** @var array<string, \Throwable> */
    private array $failures = [];

    public function __construct(
        private readonly SenderClassifier $classifier,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // first: before any other listener changes the envelope or the sending begins
        return [SendMessageToTransportsEvent::class => ['onSend', 4096]];
    }

    public function onSend(SendMessageToTransportsEvent $event): void
    {
        $token = $event->getEnvelope()->last(ActionDispatchStamp::class)?->token;
        if (null === $token) {
            return;
        }
        $assessment = $this->classifier->assess($event->getSenders(), $event->getEnvelope());
        $this->observed[$token] = $assessment;
        if (!$assessment['allowed']) {
            throw new SenderRejected($assessment['reason']);
        }
    }

    public function refuseSynchronous(string $token): void
    {
        $this->synchronousRefusals[$token] = true;
    }

    /**
     * The exception of an action dispatch, isolated before the native dispatch_on_failure middleware.
     */
    public function recordFailure(string $token, \Throwable $error): void
    {
        $this->failures[$token] = $error;
    }

    /**
     * Takes (and forgets) the observation of one action dispatch.
     *
     * @return array{observed: ?array{allowed: bool, reason: string, senders: list<array{alias: string, class: string, kind: string}>, connections: list<DbalConnection>}, synchronous_refused: bool, failure: ?\Throwable}
     */
    public function take(string $token): array
    {
        $result = ['observed' => $this->observed[$token] ?? null, 'synchronous_refused' => isset($this->synchronousRefusals[$token]), 'failure' => $this->failures[$token] ?? null];
        unset($this->observed[$token], $this->synchronousRefusals[$token], $this->failures[$token]);

        return $result;
    }

    public function reset(): void
    {
        $this->observed = [];
        $this->synchronousRefusals = [];
        $this->failures = [];
    }
}
