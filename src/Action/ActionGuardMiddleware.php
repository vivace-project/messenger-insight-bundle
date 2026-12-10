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
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;

/**
 * Runtime guard directly after send_message: an administrative dispatch only gets here when no sender
 * was selected (allow_no_senders) or a synchronous transport dispatched it again. It is refused before any handler and
 * before any journal entry; no business handler runs in the administrative HTTP, CLI or PHP process.
 *
 * @internal
 */
final class ActionGuardMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly SenderGuard $guard,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(ActionDispatchStamp::class);
        if (null !== $stamp) {
            $this->guard->refuseSynchronous($stamp->token);

            throw new SynchronousHandlingRefused();
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
