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
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;

/**
 * Records the AttemptStamps of every handler envelope (exactly one authoritative AttemptStamp).
 */
final class HandlerEnvelopeProbe
{
    /** @var list<list<int>> attempts of the AttemptStamps per handler start */
    public array $attemptStamps = [];

    #[AsEventListener(priority: -10)]
    public function onHandlerStarting(HandlerStartingEvent $event): void
    {
        if (false !== getenv('MI_TEST_BOUNDED_COLLECTORS')) {
            $this->attemptStamps = \array_slice($this->attemptStamps, -50); // long runs: no collector growth
        }
        $this->attemptStamps[] = array_map(static fn (AttemptStamp $stamp): int => $stamp->attempt, array_values(array_filter($event->envelope->all(AttemptStamp::class), static fn (mixed $s): bool => $s instanceof AttemptStamp)));
    }
}
