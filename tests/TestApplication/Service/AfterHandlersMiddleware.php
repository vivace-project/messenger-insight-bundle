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
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;

/**
 * Application middleware of the default bus: throws a raw (not envelope-aware) exception AFTER the handlers for
 * AsyncMessage with failure "after", like a flush or commit failure.
 */
final readonly class AfterHandlersMiddleware implements MiddlewareInterface
{
    public function __construct(private string $stateDir)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $result = $stack->next()->handle($envelope, $stack);
        $message = $envelope->getMessage();
        if ($message instanceof AsyncMessage && 'after' === $message->failure && null !== $envelope->last(ReceivedStamp::class)
            && (new AttemptCounter($this->stateDir))->increment('after:'.$message->id) <= $message->failTimes) {
            throw new \RuntimeException('raw failure after handlers SECRET-after');
        }

        return $result;
    }
}
