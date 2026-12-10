<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Metadata\Tags;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\ImportedMetadataStamp;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;
use Vivace\MessengerInsightBundle\Stamp\StampValues;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tracking\TrackingMiddleware;

/**
 * Insight header mapper of ONE interop transport, used only inside
 * the transport-specific copy of the native InteropSerializer (never registered globally). Version 1 contract:
 *  - technical headers, exported with tracking active: x-insight-trace-id (canonical lowercase UUID),
 *    x-insight-attempt (last business attempt, 1..999999999), x-insight-dispatched-at and x-insight-queued-at (Unix
 *    milliseconds, canonical decimal); values at most 64 bytes;
 *  - optional x-insight-label (UTF-8, at most 500 characters and 2000 bytes) and x-insight-tags (JSON array, at most
 *    ten tags of 64 characters, at most 1024 encoded bytes): export and import separately configured, off by default;
 *    exported values are the redacted, validated metadata of the message; imported ones are redacted, validated and
 *    become an ImportedMetadataStamp (lowest label source, tags after the local ones, reserved tags never);
 *  - x-insight-schedule-run-id is exported only with export_schedule_run_id (off by default), as external
 *    correlation information without schedule or task names, and never imported (no local scheduler assignment from
 *    a foreign run id);
 *  - reading: header names case-insensitive; only strings (positive integers for numeric headers of broker tables);
 *    anything invalid, oversized, ambiguous (same name twice with different values) or unknown is ignored and
 *    counted without its value; nothing throws. Import only with accept_headers: the values are unauthenticated
 *    observation data [tech-decisions/TD-078], never a security proof. Defensive import limits are no business attempt
 *    limit.
 * Never mapped: payload, handler results, errors, tracking/capture policy, manual retry, delivery, report or guard
 * information, local contexts; native identity headers are not duplicated.
 *
 * @internal
 */
final class InsightHeaderMapper implements StampHeaderMapperInterface
{
    public const string TRACE = 'x-insight-trace-id';
    public const string ATTEMPT = 'x-insight-attempt';
    public const string DISPATCHED = 'x-insight-dispatched-at';
    public const string QUEUED = 'x-insight-queued-at';
    public const string LABEL = 'x-insight-label';
    public const string TAGS = 'x-insight-tags';
    public const string SCHEDULE_RUN = 'x-insight-schedule-run-id';
    public const int MAX_TECHNICAL_BYTES = 64;
    public const int MAX_LABEL_CHARS = 500;
    public const int MAX_LABEL_BYTES = 2000;
    public const int MAX_TAGS = 10;
    public const int MAX_TAG_CHARS = 64;
    public const int MAX_TAGS_BYTES = 1024;
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    private const array KNOWN = [self::TRACE, self::ATTEMPT, self::DISPATCHED, self::QUEUED, self::LABEL, self::TAGS, self::SCHEDULE_RUN];

    public function __construct(
        private readonly string $transport,
        private readonly TransportRedaction $redaction,
        private readonly TransportDiagnostics $diagnostics,
        private readonly ?MetadataResolver $metadata = null,
        private readonly bool $acceptHeaders = false,
        private readonly bool $exportLabels = false,
        private readonly bool $importLabels = false,
        private readonly bool $exportTags = false,
        private readonly bool $importTags = false,
        private readonly bool $exportScheduleRunId = false,
    ) {
    }

    public function toHeaders(Envelope $envelope): array
    {
        $headers = [];
        try {
            $trace = TraceStamp::lastValid($envelope);
            if (null !== $trace) {
                $headers[self::TRACE] = strtolower($trace->traceId);
                if (null !== $ms = StampValues::unixMs($trace->dispatchedAtMs)) {
                    $headers[self::DISPATCHED] = (string) $ms;
                }
            }
            $attempt = TrackingMiddleware::lastValidAttempt($envelope);
            if ($attempt >= 1 && $attempt <= StampValues::INTEROP_IMPORT_MAX_ATTEMPT) {
                $headers[self::ATTEMPT] = (string) $attempt;
            }
            $queued = null;
            foreach (array_reverse($envelope->all(EnqueueStamp::class)) as $stamp) {
                if ($stamp->isValid()) {
                    $queued = $stamp->queuedAtMs;
                    break;
                }
            }
            if (null !== $queued) {
                $headers[self::QUEUED] = (string) $queued;
            }
            if ($this->exportScheduleRunId) {
                // only the run id as external correlation, never schedule or task names; never imported
                $run = $envelope->last(ScheduleRunStamp::class);
                if (null !== $run && $run->isValid()) {
                    $headers[self::SCHEDULE_RUN] = $run->runId;
                }
            }
            if (($this->exportLabels || $this->exportTags) && null !== $this->metadata) {
                $headers += $this->exportMetadata($envelope);
            }
        } catch (\Throwable) {
            ++$this->diagnostics->exportFailures; // the message is sent without (further) Insight headers
        }

        return $headers;
    }

    public function toStamps(array $headers): array
    {
        if (!$this->acceptHeaders) {
            return [];
        }
        try {
            return $this->import($this->collect($headers));
        } catch (\Throwable) {
            $this->diagnostics->ignored('x-insight-*', 'import_failure');

            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private function exportMetadata(Envelope $envelope): array
    {
        \assert(null !== $this->metadata);
        $resolved = $this->metadata->resolve($envelope, $this->transport, $envelope->last(BusNameStamp::class)?->getBusName());
        $headers = [];
        if ($this->exportLabels && null !== $resolved['label'] && null !== $label = self::fitLabel($resolved['label'])) {
            $headers[self::LABEL] = $label;
        }
        if ($this->exportTags && [] !== $resolved['tags'] && null !== $tags = self::fitTags($resolved['tags'])) {
            $headers[self::TAGS] = $tags;
        }

        return $headers;
    }

    /**
     * @param array<string, string> $values
     *
     * @return list<\Symfony\Component\Messenger\Stamp\StampInterface>
     */
    private function import(array $values): array
    {
        $stamps = [];
        $trace = isset($values[self::TRACE]) ? $this->uuid(self::TRACE, $values[self::TRACE]) : null;
        $dispatched = isset($values[self::DISPATCHED]) ? $this->ms(self::DISPATCHED, $values[self::DISPATCHED]) : null;
        $queued = isset($values[self::QUEUED]) ? $this->ms(self::QUEUED, $values[self::QUEUED]) : null;
        if (null !== $queued && null !== $dispatched && $queued < $dispatched) {
            $this->diagnostics->ignored(self::QUEUED, 'contradictory_time');
            $queued = null;
        }
        if (null !== $trace) {
            $stamps[] = new TraceStamp($trace, $dispatched);
        } elseif (null !== $dispatched) {
            $this->diagnostics->ignored(self::DISPATCHED, 'without_trace');
        }
        if (isset($values[self::ATTEMPT]) && null !== $attempt = $this->attempt($values[self::ATTEMPT])) {
            $stamps[] = new AttemptStamp($attempt);
        }
        if (null !== $queued) {
            $stamps[] = new EnqueueStamp($queued);
        }
        $label = $this->importLabels && isset($values[self::LABEL]) ? $this->label($values[self::LABEL]) : null;
        $tags = $this->importTags && isset($values[self::TAGS]) ? $this->tags($values[self::TAGS]) : [];
        if (null !== $label || [] !== $tags) {
            $stamps[] = new ImportedMetadataStamp($label, $tags);
        }

        return $stamps;
    }

    /**
     * @param array<mixed> $headers
     *
     * @return array<string, string> known x-insight-* headers with an unambiguous string value
     */
    private function collect(array $headers): array
    {
        // the same header twice (other case) with different raw values is ambiguous, also when one of the values is
        // invalid: ignored as a whole
        $raw = [];
        foreach ($headers as $name => $value) {
            if (InsightHeaders::isInteropHeader($name)) {
                $raw[strtolower((string) $name)][] = $value;
            }
        }
        $conflicts = [];
        foreach ($raw as $key => $occurrences) {
            if (\count($occurrences) > 1 && \count(array_unique(array_map(static fn (mixed $v): string => serialize($v), $occurrences))) > 1) {
                $conflicts[$key] = true;
            }
        }
        $values = [];
        foreach ($headers as $name => $value) {
            if (!InsightHeaders::isInteropHeader($name)) {
                continue;
            }
            $key = strtolower((string) $name);
            if (isset($conflicts[$key])) {
                continue;
            }
            if (!\in_array($key, self::KNOWN, true)) {
                $this->diagnostics->ignored($key, 'unknown_header');
                continue;
            }
            if (\is_int($value) && $value > 0 && \in_array($key, [self::ATTEMPT, self::DISPATCHED, self::QUEUED], true)) {
                $value = (string) $value; // broker header tables may hold integers
            }
            if (!\is_string($value)) {
                $this->diagnostics->ignored($key, 'not_a_string');
                continue;
            }
            $max = match ($key) {
                self::LABEL => self::MAX_LABEL_BYTES,
                self::TAGS => self::MAX_TAGS_BYTES,
                default => self::MAX_TECHNICAL_BYTES,
            };
            if (\strlen($value) > $max) {
                $this->diagnostics->ignored($key, 'too_long');
                continue;
            }
            if (!mb_check_encoding($value, 'UTF-8')) {
                $this->diagnostics->ignored($key, 'invalid_utf8');
                continue;
            }
            $values[$key] = $value;
        }
        foreach (array_keys($conflicts) as $key) {
            $this->diagnostics->ignored($key, 'conflicting_duplicates'); // never collected above
        }
        unset($values[self::SCHEDULE_RUN]); // never imported [tech-decisions/TD-077]

        return $values;
    }

    private function uuid(string $header, string $value): ?string
    {
        if (1 === preg_match(self::UUID, $value)) {
            return $value;
        }
        $this->diagnostics->ignored($header, '' === $value ? 'empty' : 'invalid_uuid');

        return null;
    }

    private function ms(string $header, string $value): ?int
    {
        if (1 === preg_match('/^[1-9][0-9]{0,14}$/D', $value) && null !== $ms = StampValues::unixMs((int) $value)) {
            return $ms;
        }
        $this->diagnostics->ignored($header, '' === $value ? 'empty' : 'invalid_time');

        return null;
    }

    private function attempt(string $value): ?int
    {
        if (1 === preg_match('/^[1-9][0-9]{0,8}$/D', $value)) {
            return (int) $value; // 1..999999999 [tech-decisions/TD-077]; the native attempt limit stays separate
        }
        $this->diagnostics->ignored(self::ATTEMPT, '' === $value ? 'empty' : 'invalid_attempt');

        return null;
    }

    private function label(string $value): ?string
    {
        if (mb_strlen($value, 'UTF-8') > self::MAX_LABEL_CHARS || '' === trim($value)) {
            $this->diagnostics->ignored(self::LABEL, '' === trim($value) ? 'empty' : 'too_long');

            return null;
        }
        $label = $this->redaction->label($value, ImportedMetadataStamp::class, null, $this->transport);
        if (null === $label) {
            $this->diagnostics->ignored(self::LABEL, 'redacted_or_invalid');
        }

        return $label;
    }

    /**
     * @return list<string>
     */
    private function tags(string $value): array
    {
        try {
            $decoded = json_decode($value, true, 2, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->diagnostics->ignored(self::TAGS, 'invalid_json');

            return [];
        }
        if (!\is_array($decoded) || !array_is_list($decoded) || \count($decoded) > self::MAX_TAGS) {
            $this->diagnostics->ignored(self::TAGS, 'invalid_structure');

            return [];
        }
        $tags = [];
        foreach ($decoded as $tag) {
            if (!\is_string($tag) || !Tags::isValid($tag, self::MAX_TAG_CHARS)) {
                $this->diagnostics->ignored(self::TAGS, 'invalid_tag');
                continue;
            }
            $tags[] = $tag;
        }
        $before = $this->diagnostics->reservedTagsRejected;
        // redacted, reserved technical tags removed [tech-decisions/TD-110], validated and limited like local business
        // tags
        $result = $this->redaction->tags($tags, ImportedMetadataStamp::class, null, $this->transport);
        if ($this->diagnostics->reservedTagsRejected > $before) {
            $this->diagnostics->ignored(self::TAGS, 'reserved_tag');
        }

        return $result;
    }

    /**
     * Header-safe label: valid UTF-8, at most 500 characters and 2000 bytes (cut on a character boundary).
     */
    public static function fitLabel(string $label): ?string
    {
        $label = mb_substr(mb_scrub($label, 'UTF-8'), 0, self::MAX_LABEL_CHARS, 'UTF-8');
        while (\strlen($label) > self::MAX_LABEL_BYTES) {
            $label = mb_substr($label, 0, -1, 'UTF-8');
        }

        return '' === trim($label) ? null : $label;
    }

    /**
     * Header-safe tags: JSON array of at most ten valid tags of 64 characters, at most 1024 bytes (tags dropped from
     * the end until it fits).
     *
     * @param list<string> $tags
     */
    public static function fitTags(array $tags): ?string
    {
        $tags = \array_slice(array_values(array_filter($tags, static fn (string $tag): bool => Tags::isValid($tag, self::MAX_TAG_CHARS))), 0, self::MAX_TAGS);
        while ([] !== $tags) {
            $json = json_encode($tags, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            if (\is_string($json) && \strlen($json) <= self::MAX_TAGS_BYTES) {
                return $json;
            }
            array_pop($tags);
        }

        return null;
    }
}
