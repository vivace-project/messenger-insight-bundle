<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\MessageRemovedEvent;
use Vivace\MessengerInsightBundle\Event\MessageRetriedEvent;

/**
 * Records the action events; with $fail a first listener throws (listener isolation).
 */
final class ActionEventProbe implements EventSubscriberInterface
{
    /** @var list<object> */
    public static array $events = [];
    public static bool $fail = false;

    public static function reset(): void
    {
        self::$events = [];
        self::$fail = false;
    }

    public static function getSubscribedEvents(): array
    {
        $listeners = [['failFirst', 100], ['record', 0]];

        return [MessageRetriedEvent::class => $listeners, MessageRemovedEvent::class => $listeners, AdministrativeActionCompletedEvent::class => $listeners, \Vivace\MessengerInsightBundle\Event\SchedulePausedEvent::class => $listeners, \Vivace\MessengerInsightBundle\Event\ScheduleResumedEvent::class => $listeners, \Vivace\MessengerInsightBundle\Event\ScheduleTriggeredEvent::class => $listeners, \Vivace\MessengerInsightBundle\Event\JournalPrunedEvent::class => $listeners];
    }

    public function failFirst(object $event): void
    {
        if (self::$fail) {
            throw new \RuntimeException('failing action listener');
        }
    }

    public function record(object $event): void
    {
        self::$events[] = $event;
    }
}
