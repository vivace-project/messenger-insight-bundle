<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;

/**
 * One administrative dispatch through a guarded bus, shared by the manual retry and the manual scheduler trigger.
 *
 * The SenderGuard sees the complete selected sender list before the first send [tech-decisions/TD-050]. Afterwards the
 * observation decides: refused before the first send, nothing sent, sent to every selected sender, or unconfirmed
 * (duplicate possible; never repeated automatically). A copy inside a transaction that Insight
 * does not control is not durably confirmed.
 *
 * @internal
 */
final class GuardedDispatch
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly SenderGuard $guard,
    ) {
    }

    /**
     * Success ("sent", details senders) only when the send to every selected sender was observed without error and
     * no target connection has an open transaction.
     */
    public function dispatch(Envelope $envelope, StampInterface ...$stamps): ActionResult
    {
        $token = bin2hex(random_bytes(16));
        try {
            $this->bus->dispatch($envelope->with(new ActionDispatchStamp($token), ...$stamps));
            $error = null;
        } catch (\Throwable $e) {
            $error = $e;
        }
        $observation = $this->guard->take($token);
        $observed = $observation['observed'];
        $error ??= $observation['failure']; // isolated before the native dispatch_on_failure middleware
        if (null !== $observed && !$observed['allowed']) {
            return new ActionResult(ActionStatus::Failed, 'sender_rejected', details: ['rejected' => $observed['reason'], 'senders' => $observed['senders']]); // refused before the first send
        }
        if ($observation['synchronous_refused'] && null === $observed) {
            // no sender was selected: nothing was sent, no handler ran
            return new ActionResult(ActionStatus::Failed, 'no_sender');
        }
        if ($observation['synchronous_refused']) {
            // a selected sender dispatched the envelope again: earlier senders may have stored copies
            return new ActionResult(ActionStatus::Unknown, 'dispatch_unconfirmed', duplicatePossible: true, details: ['senders' => array_column($observed['senders'], 'alias'), 'cause' => 'synchronous_handling_refused']);
        }
        if (null === $observed) {
            // the sending stage was not reached (the guard sees every send of a guarded bus): nothing was sent - unless
            // the dispatch returned normally, which a guarded bus cannot do without the guard: unconfirmed
            return null !== $error
                ? new ActionResult(ActionStatus::Failed, 'dispatch_failed_before_send', details: ['error_class' => $error::class])
                : new ActionResult(ActionStatus::Unknown, 'send_unobserved', duplicatePossible: true);
        }
        $sentTo = array_column($observed['senders'], 'alias');
        if (null !== $error) {
            // a sender may have stored the copy before the failure (several senders: any subset): unconfirmed
            return new ActionResult(ActionStatus::Unknown, 'dispatch_unconfirmed', duplicatePossible: true, details: ['error_class' => $error::class, 'senders' => $sentTo]);
        }
        foreach ($observed['connections'] as $connection) {
            if ($connection->isTransactionActive()) {
                // the copy is inside a transaction Insight does not control: not durably confirmed
                return new ActionResult(ActionStatus::Unknown, 'target_persistence_unconfirmed', duplicatePossible: true, details: ['senders' => $sentTo]);
            }
        }

        return new ActionResult(ActionStatus::Success, 'sent', details: ['senders' => $sentTo]);
    }
}
