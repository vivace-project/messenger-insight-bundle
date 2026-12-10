<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Contracts\Cache\CacheInterface;
use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Multi-host: a stateful schedule with the shared application cache and lock (Redis on several hosts;
 * filesystem and flock in single-host tests). Every second, processed directly in the scheduler worker.
 * Test hook: from the second read of the definition on, it gains a dynamic message provider or the provider
 * fails (a definition that changes between the classification of an orphan pause and its removal).
 */
#[AsSchedule('mi_mh')]
final class MultiHostSchedule implements ScheduleProviderInterface
{
    public function __construct(
        #[Autowire(service: 'cache.mi_test_scheduler')] private readonly CacheInterface $state,
        #[Autowire(service: 'lock.factory')] private readonly LockFactory $locks,
    ) {
    }

    /** 'dynamic', 'failing' or 'readded' (the task "removed" is back) from the second read on; null: the definition never changes */
    public static ?string $laterDefinition = null;
    private static int $reads = 0;

    public static function reset(): void
    {
        self::$laterDefinition = null;
        self::$reads = 0;
    }

    public function getSchedule(): Schedule
    {
        $later = null !== self::$laterDefinition && ++self::$reads > 1 ? self::$laterDefinition : null;
        if ('failing' === $later) {
            throw new \RuntimeException('The schedule provider is unavailable.');
        }
        $schedule = (new Schedule())
            ->add(RecurringMessage::every('1 second', new Envelope(new ScheduledMessage('mh'), [new ScheduleTaskIdStamp('mh')]), '2026-01-01T00:00:00+00:00'))
            ->stateful($this->state)
            ->lock($this->locks->createLock('mi_test_scheduler_mh'));
        if ('dynamic' === $later) {
            $schedule->add(RecurringMessage::every('1 hour', new CallbackMessageProvider(static fn (): array => [], 'mh-dynamic')));
        }
        if ('readded' === $later) {
            $schedule->add(RecurringMessage::every('1 hour', new Envelope(new ScheduledMessage('removed'), [new ScheduleTaskIdStamp('removed')]), '2026-01-01T00:00:00+00:00'));
        }

        return $schedule;
    }
}
