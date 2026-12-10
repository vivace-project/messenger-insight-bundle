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
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;

/**
 * Records the native scheduler events in this process (a manual trigger must not produce any).
 */
final class NativeEventProbe implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [PreRunEvent::class => ['record', -1000], PostRunEvent::class => 'record', FailureEvent::class => 'record'];
    }

    public function record(object $event): void
    {
        SchedulerProbe::$nativeEvents[] = $event::class;
    }
}
