<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Vivace\MessengerInsightBundle\Journal\Outcome;

/**
 * SyncCompletion v2 [tech-decisions/TD-015] for synchronous executions (direct bus and sync://):
 *  - dependencies per connection (TransactionLevels::dependencies());
 *  - while a dependency is open and an enclosing dispatch exists, the completion is deferred to that dispatch; when it
 *    finishes with an exception and the transaction level containing the work has ended, a provisional success
 *    becomes failed; failed attempts keep their outcome;
 *  - no enclosing dispatch but a dependency still open (transaction opened by the application around the dispatch):
 *    recorded at the end of the dispatch, best effort, counted as recordedWithOpenTransaction;
 *  - finished_at and run_ms are frozen at the execution's own end.
 * Exceptions of the business processing are passed through unchanged by the middleware.
 *
 * @internal
 */
final class SyncCompletion
{
    public int $recordedWithOpenTransaction = 0;

    public function __construct(
        private readonly ContextStore $store,
        private readonly ExecutionFinisher $finisher,
        private readonly TransactionLevels $levels,
        private readonly bool $captureMemory = true,
    ) {
    }

    /**
     * @param ?Outcome $outcome null = provisional success (handled, or failed with the enclosing result)
     */
    public function complete(ExecutionContext $context, ?Outcome $outcome, ?\Throwable $error, int $depth): void
    {
        $context->freezeEnd($this->captureMemory);
        if ($this->levels->anyOpen($context->dependsOn)) {
            if ($depth > 1) {
                $this->store->defer($depth - 1, $context, $outcome, $error);

                return;
            }
            ++$this->recordedWithOpenTransaction;
        }
        $this->finisher->finish($context, $outcome ?? Outcome::Handled, $error);
    }

    /**
     * Called by the outer middleware of dispatch $depth when it finishes.
     */
    public function flush(int $depth, ?\Throwable $enclosingError): void
    {
        foreach ($this->store->takeDeferred($depth) as [$context, $outcome, $error]) {
            if (null === $outcome && null !== $enclosingError && $this->levels->anyEnded($context->dependsOn)) {
                $this->finisher->finish($context, Outcome::Failed, $enclosingError);
                continue;
            }
            $this->complete($context, $outcome, $error, $depth);
        }
    }
}
