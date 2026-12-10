<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Handler;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ChildMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ProbeMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AttemptCounter;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ResetProbe;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;

/**
 * Test-internal instrumentation of the context cleanup under native process concurrency (C7): records per handler call
 * the Insight context state of the executing process (frames, current delivery,
 * leftovers found by the native service reset, deferred completions, resets so far) before and after a nested
 * synchronous dispatch. Reads internal services of the test container only; no product API.
 */
final class ContextProbeHandler
{
    private static int $handled = 0;

    public function __construct(
        #[Autowire('%mi_test.state_dir%')] private readonly string $stateDir,
        #[Autowire(service: 'service_container')] private readonly ContainerInterface $container,
        private readonly ResetProbe $resets,
        #[Autowire(service: 'messenger.bus.default')] private readonly MessageBusInterface $bus,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ProbeMessage $message): string
    {
        $attempt = (new AttemptCounter($this->stateDir))->increment('probe:'.$message->id);
        $before = $this->snapshot();
        if ($message->sleepMs > 0) {
            usleep($message->sleepMs * 1000);
        }
        $nested = null;
        if ($message->nested) {
            $this->bus->dispatch(new ChildMessage($message->id.'-child'));
            $nested = $this->snapshot();
        }
        file_put_contents($this->stateDir.'/c7-probe.jsonl', json_encode(['id' => $message->id, 'attempt' => $attempt, 'pid' => getmypid(), 'handled_before' => self::$handled, 'before' => $before, 'after_nested' => $nested], \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND | \LOCK_EX);
        ++self::$handled;
        if ($attempt <= $message->failTimes) {
            throw new \DomainException('probe failure for '.$message->id);
        }

        return 'ok '.$message->id;
    }

    /**
     * @return array{depth: int, frames: int, delivery: ?string, claimed: ?bool, execution: ?string, leftover_resets: int, deferred: int, resets: int, memory: int}
     */
    private function snapshot(): array
    {
        if (!$this->container->has('vivace_messenger_insight.context_store')) { // baseline without Insight
            return ['depth' => 0, 'frames' => 0, 'delivery' => null, 'claimed' => null, 'execution' => null, 'leftover_resets' => 0, 'deferred' => 0, 'resets' => $this->resets->resets, 'memory' => memory_get_usage()];
        }
        $store = $this->container->get('vivace_messenger_insight.context_store'); // public internal service
        \assert($store instanceof ContextStore);
        $delivery = $store->currentDelivery();

        return [
            'depth' => $store->depth(),
            'frames' => $store->activeFrames(),
            'delivery' => $delivery?->id,
            'claimed' => $delivery?->claimed,
            'execution' => $delivery?->execution?->executionId->toRfc4122(),
            'leftover_resets' => $store->resetsWithLeftovers,
            'deferred' => $store->pendingDeferred(),
            'resets' => $this->resets->resets,
            'memory' => memory_get_usage(),
        ];
    }
}
