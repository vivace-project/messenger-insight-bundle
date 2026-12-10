<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Process-local dispatch frame stack [tech-decisions/TD-036]: one frame per bus dispatch in this process, holding the
 * transaction
 * levels at entry, the synchronous execution of that dispatch, the claimed worker delivery, sync:// attempt
 * bookkeeping and deferred completions. No global mutable "current execution", no identification by message id,
 * trace id or object identity. Under native process concurrency each executor handles one message at a time, so one
 * stack per process is sufficient; the worker delivery itself travels in the DeliveryStamp.
 *
 * @internal
 */
final class ContextStore implements ResetInterface, CurrentDeliveryInterface
{
    /** @var array<int, array{levels: array<string, int>, execution: ?ExecutionContext, delivery: ?DeliveryContext, syncAttempts: array<string, int>, syncFailures: array<string, ExecutionContext>}> */
    private array $frames = [];
    /** @var array<int, list<array{0: ExecutionContext, 1: ?\Vivace\MessengerInsightBundle\Journal\Outcome, 2: ?\Throwable}>> */
    private array $deferred = [];
    public int $resetsWithLeftovers = 0;

    /**
     * @param array<string, int> $levels
     */
    public function enter(array $levels): int
    {
        $depth = \count($this->frames) + 1;
        $this->frames[$depth] = ['levels' => $levels, 'execution' => null, 'delivery' => null, 'syncAttempts' => [], 'syncFailures' => []];

        return $depth;
    }

    public function leave(int $depth): void
    {
        unset($this->deferred[$depth + 1]);
        while (\count($this->frames) >= $depth && [] !== $this->frames) {
            array_pop($this->frames);
        }
    }

    public function depth(): int
    {
        return \count($this->frames);
    }

    /**
     * @return array<string, int>
     */
    public function entryLevels(int $depth): array
    {
        return $this->frames[$depth]['levels'] ?? [];
    }

    public function setExecution(int $depth, ExecutionContext $context): void
    {
        if (isset($this->frames[$depth])) {
            $this->frames[$depth]['execution'] = $context;
        }
    }

    public function executionAt(int $depth): ?ExecutionContext
    {
        return $this->frames[$depth]['execution'] ?? null;
    }

    public function setDelivery(int $depth, DeliveryContext $delivery): void
    {
        if (isset($this->frames[$depth])) {
            $this->frames[$depth]['delivery'] = $delivery;
        }
    }

    public function deliveryAt(int $depth): ?DeliveryContext
    {
        return $this->frames[$depth]['delivery'] ?? null;
    }

    /**
     * Innermost worker delivery of this process (nested synchronous executions take over the worker).
     */
    public function currentDelivery(): ?DeliveryContext
    {
        for ($depth = \count($this->frames); $depth > 0; --$depth) {
            if (null !== $delivery = $this->frames[$depth]['delivery'] ?? null) {
                return $delivery;
            }
        }

        return null;
    }

    public function syncAttempt(int $depth, string $transport): int
    {
        return $this->frames[$depth]['syncAttempts'][$transport] ?? 0;
    }

    public function setSyncAttempt(int $depth, string $transport, int $attempt): void
    {
        if (isset($this->frames[$depth])) {
            $this->frames[$depth]['syncAttempts'][$transport] = $attempt;
        }
    }

    public function stashSyncFailure(int $depth, string $transport, ExecutionContext $context): void
    {
        if (isset($this->frames[$depth])) {
            $this->frames[$depth]['syncFailures'][$transport] = $context;
        }
    }

    public function takeSyncFailure(int $depth, string $transport): ?ExecutionContext
    {
        $context = $this->frames[$depth]['syncFailures'][$transport] ?? null;
        unset($this->frames[$depth]['syncFailures'][$transport]);

        return $context;
    }

    public function defer(int $depth, ExecutionContext $context, ?\Vivace\MessengerInsightBundle\Journal\Outcome $outcome, ?\Throwable $error): void
    {
        $this->deferred[$depth][] = [$context, $outcome, $error];
    }

    /**
     * @return list<array{0: ExecutionContext, 1: ?\Vivace\MessengerInsightBundle\Journal\Outcome, 2: ?\Throwable}>
     */
    public function takeDeferred(int $depth): array
    {
        $deferred = $this->deferred[$depth] ?? [];
        unset($this->deferred[$depth]);

        return $deferred;
    }

    public function activeFrames(): int
    {
        return \count($this->frames);
    }

    public function pendingDeferred(): int
    {
        return array_sum(array_map(count(...), $this->deferred));
    }

    /**
     * Native service reset (between worker messages): no frame may survive a finished message.
     */
    public function reset(): void
    {
        if ([] !== $this->frames || [] !== $this->deferred) {
            ++$this->resetsWithLeftovers;
        }
        $this->frames = [];
        $this->deferred = [];
    }
}
