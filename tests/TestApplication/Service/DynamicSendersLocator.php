<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Vivace\MessengerInsightBundle\Stamp\ActionDispatchStamp;

/**
 * Application routing that adds a sender dynamically at dispatch time - here only for the actual
 * administrative dispatch, so that the routing pre-check sees a safe list and the dispatch an unsafe one.
 */
final readonly class DynamicSendersLocator implements SendersLocatorInterface
{
    public function __construct(
        private SendersLocatorInterface $inner,
        private ContainerInterface $transports,
        private string $added,
    ) {
    }

    public function getSenders(Envelope $envelope): iterable
    {
        yield from $this->inner->getSenders($envelope);
        if (null !== $envelope->last(ActionDispatchStamp::class)) {
            $sender = $this->transports->get($this->added);
            \assert($sender instanceof \Symfony\Component\Messenger\Transport\Sender\SenderInterface);

            yield $this->added => $sender;
        }
    }
}
