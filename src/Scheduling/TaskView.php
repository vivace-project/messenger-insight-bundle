<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

/**
 * Inspected task of a schedule: effective id with its source, the native id, provider kind and readable parts of a
 * static definition (message classes, explicit task transports), trigger and next regular run dates. No message
 * factory and no dynamic provider was called to build it.
 */
final readonly class TaskView
{
    public const string PROVIDER_STATIC = 'static';
    public const string PROVIDER_DYNAMIC = 'dynamic';

    /**
     * @param list<string>             $messageClasses only for static providers
     * @param list<string>             $transports     explicit task transports of a static definition
     * @param list<\DateTimeImmutable> $nextRuns
     */
    public function __construct(
        public string $schedule,
        public string $id,
        public string $idSource,
        public string $nativeId,
        public bool $explicitIdInvalid,
        public bool $ambiguous,
        public string $provider,
        public array $messageClasses,
        public array $transports,
        public string $trigger,
        public ?string $timezone,
        public ?int $jitterSeconds,
        public string $nextRunsState,
        public ?string $nextRunsReason,
        public array $nextRuns,
        public bool $excluded,
    ) {
    }

    public function isDynamic(): bool
    {
        return self::PROVIDER_DYNAMIC === $this->provider;
    }
}
