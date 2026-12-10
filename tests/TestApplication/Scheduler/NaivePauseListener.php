<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Negative control: a naive pause on the native PreRunEvent without phase binding. It also cancels in the
 * target consumer of a redispatched copy, where the native listener then rejects the already sent message.
 */
final class NaivePauseListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [PreRunEvent::class => 'onPreRun'];
    }

    public function onPreRun(PreRunEvent $event): void
    {
        $message = $event->getMessage();
        if ($message instanceof ScheduledMessage && 'relay' === $message->id) {
            $event->shouldCancel(true);
        }
    }
}
