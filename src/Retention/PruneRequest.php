<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Metadata\Tags;

/**
 * The validated options of one prune run. Several values of one filter are combined with OR, different filters with
 * AND; every --tag must match hierarchically, no --not-tag may match. A request without options enforces the
 * configured outcome and audit retention; an execution filter or --older-than restricts the run to executions, so an
 * execution filter never deletes audit entries implicitly. Invalid values and contradicting options are rejected
 * before anything is deleted (InvalidPruneRequest).
 */
final readonly class PruneRequest
{
    /** A shorter age would delete the history of executions that may still be retried. */
    public const int MIN_AGE = 3600;
    public const int MAX_AGE = 100 * 365 * 86400;
    public const int MAX_KEEP_PER_TASK = 1000;
    public const int MAX_RUNTIME = 3600;
    public const int MAX_VALUES = 50;
    /** Synchronous executions have no transport. */
    public const string NO_TRANSPORT = '-';

    /** @var list<Outcome> */
    public array $outcomes;

    /**
     * @param list<Outcome> $outcomes
     * @param list<string>  $classes             exact message classes
     * @param list<string>  $transports          transport names; "-" for executions without a transport
     * @param list<string>  $tags                every tag must match (hierarchical: "billing" matches "billing:invoice")
     * @param list<string>  $notTags             no tag may match
     * @param list<string>  $applicationVersions exact deployment versions
     * @param ?int          $olderThan           age in seconds; null: the configured retention of each outcome
     * @param ?int          $keepPerTask         protected runs per task; null: the configured number
     * @param ?int          $batchSize           null: the configured batch size
     * @param ?int          $maxRuntime          soft time budget in seconds; null: the configured budget
     */
    public function __construct(
        public ?int $olderThan = null,
        array $outcomes = [],
        public array $classes = [],
        public array $transports = [],
        public array $tags = [],
        public array $notTags = [],
        public bool $excludeSchedules = false,
        public ?int $keepPerTask = null,
        public bool $ignoreKeepPerTask = false,
        public bool $orphans = false,
        public ?ExecutionMode $executionMode = null,
        public array $applicationVersions = [],
        public ?int $batchSize = null,
        public ?int $maxRuntime = null,
        public PruneScope $scope = PruneScope::All,
        public bool $dryRun = false,
    ) {
        $unique = [];
        foreach ($outcomes as $outcome) {
            $unique[$outcome->value] = $outcome;
        }
        $this->outcomes = array_values($unique);

        if (null !== $olderThan && $olderThan < self::MIN_AGE) {
            throw new InvalidPruneRequest('older-than', 'below_minimum');
        }
        if (null !== $olderThan && $olderThan > self::MAX_AGE) {
            throw new InvalidPruneRequest('older-than', 'out_of_range');
        }
        self::texts('class', $classes, 255);
        self::texts('transport', $transports, 64);
        self::texts('application-version', $applicationVersions, 128);
        foreach (['tag' => $tags, 'not-tag' => $notTags] as $option => $values) {
            self::count($option, $values);
            foreach ($values as $tag) {
                if (!Tags::isValid($tag, 255)) {
                    throw new InvalidPruneRequest($option, 'invalid_tag');
                }
            }
        }
        if ([] !== array_intersect($tags, $notTags)) {
            throw new InvalidPruneRequest('not-tag', 'contradicting_options');
        }
        if (null !== $keepPerTask && ($keepPerTask < 1 || $keepPerTask > self::MAX_KEEP_PER_TASK)) {
            throw new InvalidPruneRequest('keep-per-task', 'out_of_range');
        }
        if (null !== $keepPerTask && $ignoreKeepPerTask) {
            throw new InvalidPruneRequest('keep-per-task', 'contradicting_options');
        }
        if ($orphans && $excludeSchedules) {
            throw new InvalidPruneRequest('orphans', 'contradicting_options'); // orphans are scheduler executions
        }
        if (null !== $batchSize && $batchSize < 1) {
            throw new InvalidPruneRequest('batch-size', 'out_of_range');
        }
        if (null !== $maxRuntime && ($maxRuntime < 1 || $maxRuntime > self::MAX_RUNTIME)) {
            throw new InvalidPruneRequest('max-runtime', 'out_of_range');
        }
        if (PruneScope::Audit === $scope && ($this->hasExecutionFilter() || null !== $keepPerTask || $ignoreKeepPerTask)) {
            throw new InvalidPruneRequest('audit-only', 'contradicting_options');
        }
    }

    /**
     * Whether an option selects executions beyond the configured outcome retention.
     */
    public function hasExecutionFilter(): bool
    {
        return [] !== $this->outcomes || [] !== $this->classes || [] !== $this->transports || [] !== $this->tags || [] !== $this->notTags
            || $this->excludeSchedules || $this->orphans || null !== $this->executionMode || [] !== $this->applicationVersions;
    }

    /**
     * A manual deletion (beyond the configured retention): the command asks for a confirmation.
     */
    public function isManual(): bool
    {
        return null !== $this->olderThan || $this->hasExecutionFilter() || null !== $this->keepPerTask || $this->ignoreKeepPerTask;
    }

    /**
     * The data this run may delete: an execution filter or --older-than without --audit-only restricts it to
     * executions.
     */
    public function effectiveScope(): PruneScope
    {
        if (PruneScope::All === $this->scope && ($this->hasExecutionFilter() || null !== $this->olderThan)) {
            return PruneScope::Executions;
        }

        return $this->scope;
    }

    /**
     * The options for the audit entry and the output (no execution data).
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return array_filter([
            'scope' => $this->effectiveScope()->value,
            'older_than' => $this->olderThan,
            'outcomes' => array_map(static fn (Outcome $o): string => $o->value, $this->outcomes),
            'classes' => $this->classes,
            'transports' => $this->transports,
            'tags' => $this->tags,
            'not_tags' => $this->notTags,
            'exclude_schedules' => $this->excludeSchedules,
            'keep_per_task' => $this->keepPerTask,
            'ignore_keep_per_task' => $this->ignoreKeepPerTask,
            'orphans' => $this->orphans,
            'execution_mode' => $this->executionMode?->value,
            'application_versions' => $this->applicationVersions,
            'batch_size' => $this->batchSize,
            'max_runtime' => $this->maxRuntime,
            'dry_run' => $this->dryRun,
        ], static fn (mixed $value): bool => null !== $value && false !== $value && [] !== $value);
    }

    /**
     * @param list<string> $values
     */
    private static function texts(string $option, array $values, int $length): void
    {
        self::count($option, $values);
        foreach ($values as $value) {
            if ('' === $value || mb_strlen($value) > $length || 1 === preg_match('/[\x00-\x1f\x7f]/', $value) || !mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidPruneRequest($option, 'invalid_value');
            }
        }
    }

    /**
     * @param list<string> $values
     */
    private static function count(string $option, array $values): void
    {
        if (\count($values) > self::MAX_VALUES) {
            throw new InvalidPruneRequest($option, 'too_many_values');
        }
    }
}
