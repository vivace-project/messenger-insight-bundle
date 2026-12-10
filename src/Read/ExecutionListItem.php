<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

/**
 * One row of the slim list projection [tech-decisions/TD-091]: no payload, handler results, error details, stack
 * traces or long error texts. Missing measurements stay null (never 0).
 */
final readonly class ExecutionListItem
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public int $id,
        public string $executionId,
        public string $traceId,
        public ?int $attempt,
        public string $messageClass,
        public ?string $label,
        public array $tags,
        public string $transport,
        public string $executionMode,
        public string $outcome,
        public string $skipReason,
        public \DateTimeImmutable $finishedAt,
        public ?int $waitMs,
        public ?int $queueLatencyMs,
        public ?int $runMs,
        public string $worker,
        public string $bus,
        public string $applicationVersion,
        public ?int $memoryPeak,
        public ?string $scheduleRunId,
        public string $errorClass,
        public ?string $errorSummary = null,
    ) {
    }

    /**
     * Plain data for the shared cache of the latest executions (no objects in the cache).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'executionId' => $this->executionId, 'traceId' => $this->traceId, 'attempt' => $this->attempt, 'messageClass' => $this->messageClass,
            'label' => $this->label, 'tags' => $this->tags, 'transport' => $this->transport, 'executionMode' => $this->executionMode, 'outcome' => $this->outcome,
            'skipReason' => $this->skipReason, 'finishedAt' => $this->finishedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'), 'waitMs' => $this->waitMs,
            'queueLatencyMs' => $this->queueLatencyMs, 'runMs' => $this->runMs, 'worker' => $this->worker, 'bus' => $this->bus, 'applicationVersion' => $this->applicationVersion,
            'memoryPeak' => $this->memoryPeak, 'scheduleRunId' => $this->scheduleRunId, 'errorClass' => $this->errorClass, 'errorSummary' => $this->errorSummary,
        ];
    }

    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data) || !\is_int($data['id'] ?? null) || !\is_string($data['finishedAt'] ?? null) || !\is_array($data['tags'] ?? null)) {
            throw new \UnexpectedValueException('Invalid execution snapshot.');
        }
        $finished = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $data['finishedAt'], new \DateTimeZone('UTC'));
        if (false === $finished) {
            throw new \UnexpectedValueException('Invalid execution snapshot.');
        }
        $string = static fn (string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : throw new \UnexpectedValueException('Invalid execution snapshot.');
        $optional = static fn (string $key): ?string => \is_string($data[$key] ?? null) ? $data[$key] : null;
        $int = static fn (string $key): ?int => \is_int($data[$key] ?? null) ? $data[$key] : null;

        return new self(
            $data['id'], $string('executionId'), $string('traceId'), $int('attempt'), $string('messageClass'), $optional('label'),
            array_values(array_filter($data['tags'], \is_string(...))), $string('transport'), $string('executionMode'), $string('outcome'),
            $string('skipReason'), $finished, $int('waitMs'), $int('queueLatencyMs'), $int('runMs'), $string('worker'), $string('bus'),
            $string('applicationVersion'), $int('memoryPeak'), $optional('scheduleRunId'), $string('errorClass'), $optional('errorSummary'),
        );
    }

    public function shortClass(): string
    {
        $pos = strrpos($this->messageClass, '\\');

        return false === $pos ? $this->messageClass : substr($this->messageClass, $pos + 1);
    }
}
