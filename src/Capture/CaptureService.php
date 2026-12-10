<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Capture;

use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Privacy\Redaction;

/**
 * Capture of payload, handler results and error details: redaction first, then bounded
 * normalization and limits (also after filtering); a failing redactor omits the data. Stack frames never contain
 * arguments.
 *
 * @internal
 */
final class CaptureService
{
    private const int PATH_LENGTH = 1024;
    public int $omitted = 0;

    public function __construct(
        private readonly Redaction $redaction,
        private readonly Limits $limits,
        private readonly bool $captureStacktrace = true,
    ) {
    }

    public function limits(): Limits
    {
        return $this->limits;
    }

    /**
     * @return array<mixed>|null normalized payload; "@truncated" marks a cut
     */
    public function payload(object $message, CaptureContext $context): ?array
    {
        [$ok, $redacted] = $this->redaction->redact($message, $context);
        if (!$ok) {
            ++$this->omitted;

            return null;
        }
        // final encoded size incl. root marker within payload_bytes; nothing fits: omitted
        [$value, $truncated] = Normalizer::normalizeDocument($redacted, $this->limits->normalizationDepth, $this->limits->payloadBytes);
        if (null === $value && $truncated) {
            ++$this->omitted;
        }

        return $value;
    }

    /**
     * @return array{value: mixed, truncated: bool}|null
     */
    public function handlerResult(mixed $result, CaptureContext $context): ?array
    {
        [$ok, $redacted] = $this->redaction->redact($result, $context);
        if (!$ok) {
            ++$this->omitted;

            return null;
        }
        [$value, $truncated] = Normalizer::normalize($redacted, $this->limits->normalizationDepth, $this->limits->handlerResultBytes);

        return ['value' => $value, 'truncated' => $truncated];
    }

    /**
     * @return array{class: ?string, message: ?string, details: ?array<mixed>}
     */
    public function error(?\Throwable $error, CaptureContext $context): array
    {
        if (null === $error) {
            return ['class' => null, 'message' => null, 'details' => null];
        }
        $wrapped = $error instanceof HandlerFailedException ? $error->getWrappedExceptions() : [];
        $main = [] === $wrapped ? $error : array_values($wrapped)[0];
        $frames = [];
        $framesTruncated = false;
        if ($this->captureStacktrace) {
            foreach ($main->getTrace() as $i => $frame) {
                if ($i >= $this->limits->stacktraceFrames) {
                    $framesTruncated = true;
                    break;
                }
                $frames[] = array_filter([
                    'file' => $frame['file'] ?? null,
                    'line' => $frame['line'] ?? null,
                    'class' => $frame['class'] ?? null,
                    'function' => $frame['function'],
                ], static fn (mixed $v): bool => null !== $v); // never the arguments
            }
        }
        $data = ['class' => ClassName::of($main), 'message' => $main->getMessage(), 'code' => $main->getCode(), 'file' => $main->getFile(), 'line' => $main->getLine(), 'trace' => $frames];
        [$ok, $redacted] = $this->redaction->redact($data, new CaptureContext(CaptureType::Exception, $context->messageClass, $context->handlerClass, $context->transport, $context->bus));
        if (!$ok || !\is_array($redacted)) {
            ++$this->omitted;

            return ['class' => ClassName::of($main), 'message' => null, 'details' => ['redaction_failed' => true]];
        }
        $message = \is_string($redacted['message'] ?? null) ? self::cutMarked($redacted['message'], $this->limits->errorMessageBytes) : null;
        $details = array_filter([
            'code' => \is_int($redacted['code'] ?? null) || \is_string($redacted['code'] ?? null) ? $redacted['code'] : null,
            'file' => \is_string($redacted['file'] ?? null) ? self::cutPath($redacted['file']) : null,
            'line' => \is_int($redacted['line'] ?? null) ? $redacted['line'] : null,
            'frames' => self::frames($redacted['trace'] ?? [], $this->limits->stacktraceFrames),
            'frames_truncated' => $framesTruncated ?: null,
            'handlers' => self::otherFailures($wrapped),
        ], static fn (mixed $v): bool => null !== $v && [] !== $v);
        [$details] = Normalizer::normalizeDocument($details, 4, $this->limits->errorDetailsBytes); // encoded, incl. marks

        return ['class' => ClassName::of($main), 'message' => $message, 'details' => $details];
    }

    /**
     * Error text within $bytes incl. the visible cut mark "..." (valid UTF-8, never more than $bytes).
     */
    private static function cutMarked(string $value, int $bytes): string
    {
        $value = mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
        if (\strlen($value) <= $bytes) {
            return $value;
        }

        return $bytes < 3 ? '' : Normalizer::cutBytes($value, $bytes - 3).'...';
    }

    /**
     * Paths and frame names within PATH_LENGTH characters, a cut is visibly marked with "...".
     */
    private static function cutPath(string $value): string
    {
        return mb_strlen($value) <= self::PATH_LENGTH ? $value : mb_substr($value, 0, self::PATH_LENGTH - 3).'...';
    }

    /**
     * @return list<array<string, int|string>>
     */
    private static function frames(mixed $frames, int $max): array
    {
        if (!\is_array($frames)) {
            return [];
        }
        $result = [];
        foreach ($frames as $frame) {
            if (\count($result) >= $max || !\is_array($frame)) {
                break;
            }
            $clean = [];
            foreach (['file', 'line', 'class', 'function'] as $key) {
                $value = $frame[$key] ?? null;
                if (\is_string($value)) {
                    $clean[$key] = self::cutPath($value);
                } elseif (\is_int($value)) {
                    $clean[$key] = $value;
                }
            }
            $result[] = $clean;
        }

        return $result;
    }

    /**
     * Further handler failures besides the main error (class names only).
     *
     * @param array<string|int, \Throwable> $wrapped
     *
     * @return list<array{handler: string, class: string}>
     */
    private static function otherFailures(array $wrapped): array
    {
        $result = [];
        foreach (\array_slice($wrapped, 1, null, true) as $handler => $exception) {
            $result[] = ['handler' => (string) $handler, 'class' => ClassName::of($exception)];
        }

        return $result;
    }
}
