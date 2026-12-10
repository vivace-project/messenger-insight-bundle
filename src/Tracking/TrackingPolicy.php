<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Vivace\MessengerInsightBundle\Attribute\CaptureHandlerResults;
use Vivace\MessengerInsightBundle\Attribute\CapturePayload;
use Vivace\MessengerInsightBundle\Attribute\Tracked;
use Vivace\MessengerInsightBundle\Attribute\Untracked;
use Vivace\MessengerInsightBundle\Integration\NativeMessageMetadata;
use Vivace\MessengerInsightBundle\Metadata\ClassHierarchy;
use Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;
use Vivace\MessengerInsightBundle\Stamp\UntrackedStamp;

/**
 * Tracking and capture priorities (ranks 1-8):
 *  1. Kill-switch: with enabled: false no tracking service is loaded at all.
 *  2. Not overridable: mail payload never journalized; technical redispatch wrappers are no business execution.
 *  3. An explicit false for payload/handler results wins regardless of its source.
 *  4. Tracking levels [tech-decisions/TD-112]: explicit dispatch stamps > attributes of the concrete message class >
 *     inherited
 *     attributes (parent classes and interfaces, one level) > global configuration (defaults and exclude by
 *     class/parent/interface). The first level with an applicable Tracked decides; within one level Untracked wins;
 *     a full Untracked wins over a conditional onlyWithoutHandler (also from a higher level) regardless of order. A
 *     Tracked that does not apply to the dispatch kind (sync: false on a synchronous dispatch) decides nothing.
 *     Resolution cached per class.
 *  5. onlyWithoutHandler excludes only on a positively determined missing handler; otherwise the message is
 *     tracked normally.
 * Asynchronous tracking is on and synchronous off by default; #[Tracked(sync: true)] or
 * TrackedStamp(sync: true) opt in to synchronous tracking.
 *
 * @internal
 */
final class TrackingPolicy
{
    /** @var array<class-string, array{levels: list<array{untracked: ?bool, tracked: ?bool}>, payload: ?bool, results: ?bool, excluded: bool}> */
    private array $classes = [];

    /**
     * @param list<string>        $exclude              class or interface names excluded by configuration
     * @param array<string, bool> $autoTraceByTransport transport name => auto_trace override
     */
    public function __construct(
        private readonly bool $async = true,
        private readonly bool $sync = false,
        private readonly bool $autoTrace = true,
        private readonly array $exclude = [],
        private readonly bool $capturePayload = false,
        private readonly bool $captureHandlerResults = false,
        private readonly array $autoTraceByTransport = [],
    ) {
    }

    public function autoTrace(): bool
    {
        return $this->autoTrace;
    }

    /**
     * Automatic trace continuation for a message received on $transport: the transport override of
     * transports.overrides.<name>.auto_trace, otherwise tracking.auto_trace. Controls only the automatic trace
     * creation, never tracking, stamp policy or header acceptance.
     */
    public function autoTraceFor(?string $transport): bool
    {
        return null !== $transport && \is_bool($this->autoTraceByTransport[$transport] ?? null) ? $this->autoTraceByTransport[$transport] : $this->autoTrace;
    }

    public function decide(Envelope $envelope, DispatchKind $kind): TrackingDecision
    {
        $message = $envelope->getMessage();
        if ($message instanceof RedispatchMessage) {
            return TrackingDecision::untracked(); // technical forwarding, no business execution [tech-decisions/TD-065]
        }
        $class = $this->resolve($message::class);
        $worker = DispatchKind::Worker === $kind;
        $onlyWithoutHandler = false;
        $tracked = null;

        $trackedStamp = $envelope->last(TrackedStamp::class);
        // all UntrackedStamps count: a full exclusion is never lifted by a weaker conditional stamp of the same level,
        // regardless of the order
        foreach ($envelope->all(UntrackedStamp::class) as $untrackedStamp) {
            if (!$untrackedStamp->onlyWithoutHandler) {
                return TrackingDecision::untracked();
            }
            $onlyWithoutHandler = true;
        }
        if (null !== $trackedStamp && ($worker || $trackedStamp->sync)) {
            $tracked = true;
        }
        foreach ($class['levels'] as $level) { // concrete class, then inherited attributes [tech-decisions/TD-112]
            if (null !== $tracked) {
                break; // decided by a higher level
            }
            if (null !== $level['untracked']) {
                if (!$level['untracked']) {
                    return TrackingDecision::untracked();
                }
                $onlyWithoutHandler = true;
            }
            if (null !== $level['tracked'] && ($worker || $level['tracked'])) {
                $tracked = true;
            }
        }
        if (null === $tracked && $class['excluded']) {
            return TrackingDecision::untracked();
        }
        $tracked ??= $worker ? $this->async : $this->sync;
        if (!$tracked) {
            return TrackingDecision::untracked();
        }

        return new TrackingDecision(
            true,
            // mail: neither payload nor handler result (the SentMessage carries the whole email)
            !NativeMessageMetadata::isMail($message) && $this->capture(self::stampDecision($envelope->all(CapturePayloadStamp::class)), $class['payload'], $this->capturePayload),
            !NativeMessageMetadata::isMail($message) && $this->capture(self::stampDecision($envelope->all(CaptureHandlerResultsStamp::class)), $class['results'], $this->captureHandlerResults),
            $onlyWithoutHandler,
        );
    }

    /**
     * Whether a TraceStamp is worth adding at the original dispatch: the message may be tracked asynchronously or
     * synchronously and automatic trace creation is on. Avoids needless work for excluded messages.
     */
    public function wantsTrace(Envelope $envelope): bool
    {
        return $this->autoTrace
            && ($this->decide($envelope, DispatchKind::Worker)->tracked || $this->decide($envelope, DispatchKind::DirectSync)->tracked);
    }

    /**
     * All capture stamps count: one explicit false wins over any number of true stamps (rank 3).
     *
     * @param array<CapturePayloadStamp|CaptureHandlerResultsStamp> $stamps
     */
    private static function stampDecision(array $stamps): ?bool
    {
        $decision = null;
        foreach ($stamps as $stamp) {
            if (!$stamp->enabled) {
                return false;
            }
            $decision = true;
        }

        return $decision;
    }

    private function capture(?bool $stamp, ?bool $attribute, bool $config): bool
    {
        if (false === $stamp || false === $attribute) {
            return false; // explicit non-release wins regardless of the source (rank 3)
        }

        return $stamp ?? $attribute ?? $config;
    }

    /**
     * @param class-string $class
     *
     * @return array{levels: list<array{untracked: ?bool, tracked: ?bool}>, payload: ?bool, results: ?bool, excluded: bool}
     */
    private function resolve(string $class): array
    {
        if (isset($this->classes[$class])) {
            return $this->classes[$class];
        }
        $payload = $results = null;
        $explicitPayloadFalse = $explicitResultsFalse = false;
        // level 0: attributes declared on the concrete class; level 1: inherited from parents and interfaces
        $levels = [['untracked' => null, 'tracked' => null], ['untracked' => null, 'tracked' => null]];
        foreach (ClassHierarchy::of($class) as $i => $reflection) {
            $level = 0 === $i ? 0 : 1;
            foreach ($reflection->getAttributes(Untracked::class) as $attribute) {
                $only = $attribute->newInstance()->onlyWithoutHandler;
                $current = $levels[$level]['untracked'];
                $levels[$level]['untracked'] = null === $current ? $only : ($current && $only); // a full exclusion wins
            }
            foreach ($reflection->getAttributes(Tracked::class) as $attribute) {
                // several Tracked on one level: synchronous opt-in if any of them opts in (order independent)
                $levels[$level]['tracked'] = (true === $levels[$level]['tracked']) || $attribute->newInstance()->sync;
            }
            foreach ($reflection->getAttributes(CapturePayload::class) as $attribute) {
                $enabled = $attribute->newInstance()->enabled;
                $explicitPayloadFalse = $explicitPayloadFalse || !$enabled;
                $payload ??= $enabled;
            }
            foreach ($reflection->getAttributes(CaptureHandlerResults::class) as $attribute) {
                $enabled = $attribute->newInstance()->enabled;
                $explicitResultsFalse = $explicitResultsFalse || !$enabled;
                $results ??= $enabled;
            }
        }
        $excluded = false;
        foreach ($this->exclude as $excludedType) {
            if (is_a($class, $excludedType, true)) {
                $excluded = true;
                break;
            }
        }

        return $this->classes[$class] = [
            'levels' => $levels,
            'payload' => $explicitPayloadFalse ? false : $payload,
            'results' => $explicitResultsFalse ? false : $results,
            'excluded' => $excluded,
        ];
    }
}
