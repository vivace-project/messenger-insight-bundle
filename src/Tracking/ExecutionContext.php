<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;

/**
 * Mutable state of one observed attempt from the TrackingMiddleware to its single journal insert.
 *
 * @internal
 */
final class ExecutionContext
{
    public bool $handlerStarted = false;
    public bool $recorded = false;
    /** Reduced execution [tech-decisions/TD-037]: rebuilt without report from a positive handler proof; no timings. */
    public bool $reduced = false;
    public ?\DateTimeImmutable $startedAt = null;
    public ?\DateTimeImmutable $finishedAt = null;
    public ?int $endHrtime = null;
    public ?int $runMs = null;
    public ?int $memoryPeak = null;
    public ?\DateTimeImmutable $receivedAt = null;
    public ?\DateTimeImmutable $queuedAt = null;
    public ?\DateTimeImmutable $availableAt = null;
    public ?int $waitMs = null;
    public ?int $queueLatencyMs = null;
    public ?string $messageId = null;
    public ?string $correlationId = null;
    public ?string $causationId = null;
    public ?string $bus = null;
    public ?string $workerId = null;
    public ?string $worker = null;
    public ?string $skipReason = null;
    public ?string $label = null;
    /** @var list<string> */
    public array $tags = [];
    /** @var array<mixed>|null normalized and redacted payload */
    public ?array $payload = null;
    /** Scheduler run of the message (stamp of the Insight scheduler integration), structured journal fields. */
    public ?ScheduleRunStamp $schedule = null;
    /** @var list<array<string, mixed>> handler entries (name, status, run_ms, memory_delta, error_class, result...) */
    public array $handlers = [];
    /** @var array<string, array{0: int, 1: ?int}> handler name => [hrtime start, memory at start] */
    public array $handlerStarts = [];
    /** Bytes of captured handler results so far (total budget). */
    public int $handlerResultBytes = 0;
    public bool $handlerDetailsTruncated = false;
    /** Encoded size of the collected handler entries (running budget while collecting). */
    public int $handlerDetailsBytes = 0;
    /** @var array<string, int> connections whose enclosing transaction decides durability (sync only) */
    public array $dependsOn = [];

    public function __construct(
        public readonly Uuid $executionId,
        public readonly string $traceId,
        public readonly ?int $attempt,
        public readonly DispatchKind $kind,
        public readonly string $messageClass,
        public readonly ?string $transport,
        public readonly ?\DateTimeImmutable $dispatchedAt,
        public readonly ?int $redeliveryCount,
        public readonly int $depth,
        public readonly int $startHrtime,
        public readonly TrackingDecision $decision,
    ) {
    }

    public function mode(): ExecutionMode
    {
        return $this->kind->mode();
    }

    /**
     * Freezes the own processing end [tech-decisions/TD-015]: finished_at, run_ms and the indicative memory peak are
     * taken at the
     * execution's own end in the executing process; deferral of the outcome decision must not stretch them.
     */
    public function freezeEnd(bool $captureMemory): void
    {
        if (null !== $this->endHrtime) {
            return;
        }
        $this->endHrtime = hrtime(true);
        $this->finishedAt = Time::now();
        $this->runMs = max(0, (int) round(($this->endHrtime - $this->startHrtime) / 1_000_000));
        $this->memoryPeak = $captureMemory ? memory_get_peak_usage(true) : null;
    }
}
