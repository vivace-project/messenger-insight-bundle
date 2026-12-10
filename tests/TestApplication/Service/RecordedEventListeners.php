<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Vivace\MessengerInsightBundle\Event\ExecutionRecordedEvent;

/**
 * A failing listener (higher priority, runs first) and a collecting listener: the second must still be called and
 * the business processing must not be affected.
 */
final class RecordedEventListeners
{
    /** @var list<ExecutionRecordedEvent> */
    public array $events = [];

    public function __construct(#[Autowire('%mi_test.state_dir%')] private readonly string $stateDir)
    {
    }

    #[AsEventListener(priority: 10)]
    public function failing(ExecutionRecordedEvent $event): void
    {
        if (null !== $event->label && str_contains($event->label, 'listener-fails')) {
            throw new \RuntimeException('listener failure');
        }
    }

    #[AsEventListener(priority: 0)]
    public function collect(ExecutionRecordedEvent $event): void
    {
        $this->events[] = $event;
        if (false !== getenv('MI_TEST_BOUNDED_COLLECTORS')) {
            $this->events = \array_slice($this->events, -50); // long runs: the test collector must not distort memory
        }
        if (is_dir($this->stateDir)) {
            @file_put_contents($this->stateDir.'/events.jsonl', json_encode(['execution_id' => $event->executionId, 'outcome' => $event->outcome->value, 'class' => $event->messageClass])."\n", \FILE_APPEND | \LOCK_EX);
        }
    }
}
