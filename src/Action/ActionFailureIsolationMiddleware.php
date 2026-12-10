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
 * Isolates the failure of an administrative dispatch directly inside the native dispatch_on_failure middleware: that
 * middleware dispatches the application's failure message of every
 * envelope without ReceivedStamp whose dispatch throws - for a refused or failed Insight retry this would happen in
 * the administrative process (an unrouted failure message would even be handled there). For envelopes with the local
 * ActionDispatchStamp the exception is recorded for MessageActions and the dispatch returns normally; middleware
 * further inside (e.g. doctrine_transaction) still sees the exception. The DispatchOnFailureStamp stays with the
 * message: a later real failure in a worker dispatches the failure message natively. Other dispatches are untouched.
 *
 * @internal
 */
final class ActionFailureIsolationMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly SenderGuard $guard,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(ActionDispatchStamp::class);
        if (null === $stamp) {
            return $stack->next()->handle($envelope, $stack);
        }
        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            $this->guard->recordFailure($stamp->token, $e);

            return $envelope;
        }
    }
}
