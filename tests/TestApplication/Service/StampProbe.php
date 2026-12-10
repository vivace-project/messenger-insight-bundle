<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\HandlerStartingEvent;
use Vivace\MessengerInsightBundle\Stamp\InsightStampInterface;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;

/**
 * Insight stamps that arrived with the envelope a handler sees (classes, last trace id).
 */
final class StampProbe
{
    /** @var list<array{classes: list<string>, trace: ?string}> */
    public array $seen = [];

    #[AsEventListener(priority: 10)]
    public function onHandlerStarting(HandlerStartingEvent $event): void
    {
        $classes = [];
        foreach ($event->envelope->all() as $class => $stamps) {
            if (is_a($class, InsightStampInterface::class, true)) {
                $classes[] = $class;
            }
        }
        sort($classes);
        $this->seen[] = ['classes' => $classes, 'trace' => $event->envelope->last(TraceStamp::class)?->traceId];
        if (false !== getenv('MI_TEST_BOUNDED_COLLECTORS')) {
            $this->seen = \array_slice($this->seen, -50); // long runs: the test collector must not distort memory
        }
    }
}
