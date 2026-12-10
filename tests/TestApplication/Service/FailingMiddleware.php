<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;

/**
 * Application middleware of the default bus that fails the next $remaining received envelopes before the handler
 * (middleware error before the handler start). Inactive by default.
 */
final class FailingMiddleware implements MiddlewareInterface
{
    public int $remaining = 0;
    /** Received envelopes returned without calling the handlers (an application filter middleware). */
    public int $swallow = 0;
    /** The next administrative retry dispatches fail before the sending stage. */
    public int $failAction = 0;
    /** The next administrative retry dispatches end before the sending stage without an error. */
    public int $swallowAction = 0;

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if ($this->remaining > 0 && null !== $envelope->last(ReceivedStamp::class)) {
            --$this->remaining;

            throw new \RuntimeException('application middleware failure before the handler');
        }
        if ($this->swallow > 0 && null !== $envelope->last(ReceivedStamp::class)) {
            --$this->swallow;

            return $envelope;
        }
        if ($this->failAction > 0 && null !== $envelope->last(ActionDispatchStamp::class)) {
            --$this->failAction;

            throw new \RuntimeException('application middleware failure before the send');
        }
        if ($this->swallowAction > 0 && null !== $envelope->last(ActionDispatchStamp::class)) {
            --$this->swallowAction;

            return $envelope;
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
