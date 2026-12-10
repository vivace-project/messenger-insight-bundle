<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Worker;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRateLimitedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Event\WorkerTransportCoolingDownEvent;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\LogThrottle;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Stamp\WorkerDeliveryStamp;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\WorkerIdentity;

/**
 * Worker lifecycle from native events only, in the receiving process of messenger:consume. No heartbeat timer, no
 * thread, no background process, no own IPC: executor
 * processes of the native process concurrency dispatch no worker events and get no registry entry
 * [tech-decisions/TD-039].
 *
 * Writes: registration, stop and the change from a last written "idle" to "busy" immediately; every
 * other change (completions, counters, cooldown, rate limit) is collected and written at most once per update
 * interval at the next native event; without changes a heartbeat write at most once per heartbeat interval. Native
 * heartbeat gaps (blocking sequential handler, full concurrency slots, stop drain) are accepted. Local intervals use
 * the monotonic clock, the stored times are Unix ms for cross-host reading. Every failure is isolated: the business
 * processing never depends on the registry (fail-open), failures are logged throttled and retried at the next write.
 *
 * Abnormal ends (crash, SIGKILL, OOM) dispatch no WorkerStoppedEvent: the entry stays until its TTL (busy_ttl when it
 * was busy) and turns stale; the registry never declares a worker dead.
 *
 * @internal
 */
final class WorkerMonitor implements EventSubscriberInterface
{
    private ?WorkerState $state = null;
    private ?int $concurrency = null;
    /** @var list<string>|null */
    private ?array $queues = null;
    private bool $consumerCommand = true;
    private int $sequence = 0;
    private bool $dirty = false;
    private ?WorkerActivity $written = null;
    private ?int $lastWriteNs = null;
    private ?int $lastIndexCheckNs = null;
    private bool $indexed = false;
    public int $writes = 0;
    public int $writeFailures = 0;
    public int $indexFailures = 0;

    public function __construct(
        private readonly WorkerRegistry $registry,
        private readonly WorkerIdentity $identity,
        private readonly ?ExecutionRecorder $recorder = null,
        private readonly ?string $applicationVersion = null,
        private readonly int $heartbeatInterval = 15,
        private readonly int $updateInterval = 2,
        private readonly int $idleTtl = 600,
        private readonly int $busyTtl = 86400,
        private readonly ?LoggerInterface $logger = null,
        private readonly LogThrottle $throttle = new LogThrottle(),
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'console.command' => ['onConsoleCommand', 0],
            // after TrackingListener::onWorkerStarted (identity restart) and before nothing else of Insight
            WorkerStartedEvent::class => ['onStarted', -100],
            WorkerRunningEvent::class => ['onRunning', -100],
            // last: another listener may still refuse the handling (shouldHandle)
            WorkerMessageReceivedEvent::class => ['onReceived', -1024],
            // after the TrackingListener outcome observation (-200), which resolves the executor report of the delivery
            WorkerMessageHandledEvent::class => ['onHandled', -250],
            WorkerMessageFailedEvent::class => ['onFailed', -250],
            WorkerRateLimitedEvent::class => ['onRateLimited', 0],
            WorkerTransportCoolingDownEvent::class => ['onCoolingDown', 0],
            WorkerStoppedEvent::class => ['onStopped', -100],
        ];
    }

    /**
     * The configured concurrency maximum and queue restriction of messenger:consume are only observable from its
     * console input (not determinable = unknown, never 0). The native failed:retry command runs a worker too;
     * it is a manual operation, not a consumer, and gets no registry entry.
     */
    public function onConsoleCommand(object $event): void
    {
        try {
            if (!$event instanceof \Symfony\Component\Console\Event\ConsoleCommandEvent) {
                return;
            }
            $name = $event->getCommand()?->getName();
            $this->consumerCommand = 'messenger:failed:retry' !== $name;
            if ('messenger:consume' !== $name) {
                return;
            }
            $input = $event->getInput();
            $concurrency = $input->hasOption('concurrency') ? $input->getOption('concurrency') : null;
            $this->concurrency = is_numeric($concurrency) && (int) $concurrency > 0 ? (int) $concurrency : null;
            $queues = $input->hasOption('queues') ? $input->getOption('queues') : null;
            $this->queues = \is_array($queues) && [] !== $queues ? array_values(array_filter($queues, 'is_string')) : null;
        } catch (\Throwable) {
        }
    }

    public function onStarted(WorkerStartedEvent $event): void
    {
        if (!$this->consumerCommand) {
            return;
        }
        try {
            $this->identity->restart();
            $metadata = $event->getWorker()->getMetadata();
            $this->state = new WorkerState(
                $this->identity->id(),
                gethostname() ?: 'unknown',
                getmypid() ?: 0,
                Time::nowMs(),
                $this->applicationVersion,
                array_values(array_filter($metadata->getTransportNames(), 'is_string')),
                null === $metadata->getQueueNames() ? $this->queues : array_values(array_filter($metadata->getQueueNames(), 'is_string')),
                $this->concurrency,
            );
            $this->sequence = 0;
            $this->written = null;
            $this->indexed = false;
            $this->lastIndexCheckNs = null;
            $this->write(); // registration: immediately, entry and index
        } catch (\Throwable $e) {
            $this->log('register', $e);
        }
    }

    public function onRunning(WorkerRunningEvent $event): void
    {
        $this->maybeWrite();
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $state = $this->state;
        if (null === $state) {
            return;
        }
        try {
            if (!$event->shouldHandle()) {
                $state->notHandled();
                $this->dirty = true;

                return;
            }
            $key = (string) ++$this->sequence;
            $envelope = $event->getEnvelope();
            $tracked = null !== $envelope->last(DeliveryStamp::class);
            $event->addStamps(new WorkerDeliveryStamp($key));
            $state->received($key, $event->getReceiverName(), Time::nowMs(), $tracked, $tracked ? $envelope->getMessage()::class : null);
            $this->dirty = true;
            if (WorkerActivity::Busy !== $this->written) {
                $this->write(); // idle → busy immediately: a long blocking handler must not stay "idle"
            }
        } catch (\Throwable $e) {
            $this->log('receive', $e);
        }
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $this->complete($event->getEnvelope(), DeliveryOutcome::HANDLED);
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $this->complete($event->getEnvelope(), $event->willRetry() ? DeliveryOutcome::RETRYING : DeliveryOutcome::FAILED);
    }

    public function onRateLimited(WorkerRateLimitedEvent $event): void
    {
        if (null === $this->state) {
            return;
        }
        $transport = $event->getTransportName();
        $this->state->rateLimits[$transport] = ['count' => ($this->state->rateLimits[$transport]['count'] ?? 0) + 1, 'last_ms' => Time::nowMs()];
        $this->dirty = true; // the waiting time is not part of the native event
    }

    public function onCoolingDown(WorkerTransportCoolingDownEvent $event): void
    {
        if (null === $this->state) {
            return;
        }
        try {
            $end = $event->getStatus()->getEnd();
            // the native end is an expectation: not evented, cleared by the next actual receive from this transport
            $this->state->cooldowns[$event->getTransportName()] = ['since_ms' => Time::nowMs(), 'expected_end_ms' => null === $end ? null : (int) $end->format('Uv')];
            $this->dirty = true;
            $this->maybeWrite();
        } catch (\Throwable $e) {
            $this->log('cooldown', $e);
        }
    }

    public function onStopped(WorkerStoppedEvent $event): void
    {
        $state = $this->state;
        if (null === $state) {
            return;
        }
        $this->state = null;
        try {
            $state->stopping = true;
            if (!$this->registry->delete($state->id)) {
                $this->log('stop', null);
            }
            if (!$this->registry->unindex($state->id, $this->idleTtl)) {
                ++$this->indexFailures;
            }
        } catch (\Throwable $e) {
            $this->log('stop', $e);
        }
        $this->concurrency = null;
        $this->queues = null;
        $this->consumerCommand = true;
    }

    /**
     * @param DeliveryOutcome::HANDLED|DeliveryOutcome::RETRYING|DeliveryOutcome::FAILED $outcome
     */
    private function complete(\Symfony\Component\Messenger\Envelope $envelope, string $outcome): void
    {
        $state = $this->state;
        if (null === $state) {
            return;
        }
        try {
            $key = $envelope->last(WorkerDeliveryStamp::class)?->key;
            if (null === $key) {
                return;
            }
            if ($state->completed($key, DeliveryOutcome::classify($envelope, $outcome))) {
                $delivery = $envelope->last(DeliveryStamp::class)?->delivery;
                if (null !== $delivery && $delivery->reportApplied) {
                    // journal deltas observed in the executor of this delivery (process concurrency, from the report channel)
                    $state->executorJournalErrors += $delivery->executorJournalErrors;
                    $state->executorJournalDropped += $delivery->executorJournalDropped;
                }
                $this->dirty = true;
                $this->maybeWrite();
            }
        } catch (\Throwable $e) {
            $this->log('complete', $e);
        }
    }

    private function maybeWrite(): void
    {
        if (null === $this->state) {
            return;
        }
        $elapsed = null === $this->lastWriteNs ? \PHP_INT_MAX : hrtime(true) - $this->lastWriteNs;
        if (($this->dirty && $elapsed >= $this->updateInterval * 1_000_000_000) || $elapsed >= $this->heartbeatInterval * 1_000_000_000) {
            $this->write();
        }
    }

    private function write(): void
    {
        $state = $this->state;
        if (null === $state) {
            return;
        }
        $now = hrtime(true);
        $busy = $state->busy();
        $snapshot = $state->snapshot(Time::nowMs(), [
            'errors' => $this->recorder->journalErrors ?? 0,
            'dropped' => $this->recorder->journalDropped ?? 0,
            'breaker_open' => null !== $this->recorder && 'closed' !== $this->breakerState(),
        ]);
        $ttl = $busy ? $this->busyTtl : $this->idleTtl;
        $this->lastWriteNs = $now; // also after a failure: the next attempt follows the normal throttling
        if (!$this->registry->save($snapshot, $ttl)) {
            ++$this->writeFailures;
            $this->log('write', null);

            return;
        }
        ++$this->writes;
        $this->written = $busy ? WorkerActivity::Busy : WorkerActivity::Idle;
        $this->dirty = false;
        // the index is checked at the registration and then at most once per heartbeat interval; a missing index entry
        // (cache reset, cleanup after a long gap) is repaired under the lock [tech-decisions/TD-041]
        if (!$this->indexed || null === $this->lastIndexCheckNs || $now - $this->lastIndexCheckNs >= $this->heartbeatInterval * 1_000_000_000) {
            $this->lastIndexCheckNs = $now;
            $this->indexed = true === $this->registry->indexContains($state->id) || $this->registry->index($state->id, $ttl);
            if (!$this->indexed) {
                ++$this->indexFailures;
                $this->log('index', null);
            }
        }
    }

    private function breakerState(): string
    {
        try {
            return $this->recorder?->breaker()->state() ?? 'closed';
        } catch (\Throwable) {
            return 'closed';
        }
    }

    private function log(string $operation, ?\Throwable $error): void
    {
        try {
            $suppressed = $this->throttle->admit('worker_registry.'.$operation);
            if (null !== $suppressed) {
                $this->logger?->warning('Messenger Insight could not update the worker registry ({operation}).', ['operation' => $operation, 'error_category' => null === $error ? null : $error::class, 'suppressed' => $suppressed]);
            }
        } catch (\Throwable) {
            // a failing logger never reaches the worker
        }
    }
}
