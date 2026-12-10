<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Psr\Log\LoggerInterface;
use Vivace\MessengerInsightBundle\Journal\LogThrottle;

/**
 * Counters of the transport boundary: ignored interop header values by reason,
 * removed Insight headers and stamps, transport redaction outcomes. Never values, only header names (cut) and
 * reasons; logging is throttled per reason. Process-lifetime counters for the Doctor.
 *
 * @internal
 */
final class TransportDiagnostics
{
    /** @var array<string, int> reason => count */
    public array $ignoredHeaders = [];
    /** Insight stamp headers or x-insight-* headers removed at a policy boundary (incoming and outgoing). */
    public int $headersRemoved = 0;
    /** Insight stamps removed from envelopes at a none boundary or after an interop decode. */
    public int $stampsRemoved = 0;
    /** Label or tags stamps whose value the redactor changed before a transport serialization. */
    public int $redactedForTransport = 0;
    /** Label or tags stamps removed before a transport serialization (redactor failure, empty or invalid value). */
    public int $droppedForTransport = 0;
    /** Reserved technical tags removed from business tag stamps or interop headers [tech-decisions/TD-110]. */
    public int $reservedTagsRejected = 0;
    /** Interop exports that failed (metadata resolution or encoding); the message is sent without the header. */
    public int $exportFailures = 0;
    /** Decoded envelopes whose nested envelopes contain themselves, rejected as a native decoding failure. */
    public int $nestedCyclesRejected = 0;
    private readonly LogThrottle $throttle;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->throttle = new LogThrottle();
    }

    public function ignored(int|string $header, string $reason): void
    {
        $this->ignoredHeaders[$reason] = ($this->ignoredHeaders[$reason] ?? 0) + 1;
        try {
            if (null === $this->logger || null === $suppressed = $this->throttle->admit('ignored.'.$reason)) {
                return;
            }
            $this->logger->info('Messenger Insight ignored an interop header value.', [
                'header' => mb_substr(mb_scrub((string) $header, 'UTF-8'), 0, 64),
                'reason' => $reason,
                'suppressed' => $suppressed,
            ]);
        } catch (\Throwable) {
            // diagnostics never reach the business processing
        }
    }
}
