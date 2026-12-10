<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

/**
 * Groups of one dimension, sorted by attempts (descending), at most $limit rows. The totals are computed separately:
 * root-tag groups overlap (one execution per root at most once, but in several roots), so their sum is no total.
 * sortedBy() orders the loaded rows by another key figure; it does not load other groups.
 */
final readonly class GroupTable
{
    public const string CLASS_ = 'class';
    public const string TRANSPORT = 'transport';
    public const string ROOT_TAG = 'root_tag';
    public const string MODE = 'mode';
    public const string VERSION = 'version';
    public const array DIMENSIONS = [self::CLASS_, self::TRANSPORT, self::ROOT_TAG, self::MODE, self::VERSION];
    public const array SORTS = ['attempts', 'failed', 'attempt_failure_rate', 'completion_failure_rate', 'retry_rate', 'wait', 'queue_latency', 'run', 'memory', 'throughput'];

    /**
     * @param list<GroupRow> $rows
     */
    public function __construct(
        public string $dimension,
        public array $rows,
        public Kpis $totals,
        public bool $limitReached,
        public bool $overlapping,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['dimension' => $this->dimension, 'rows' => array_map(static fn (GroupRow $r): array => [$r->key, $r->kpis->toArray()], $this->rows), 'totals' => $this->totals->toArray(), 'more' => $this->limitReached, 'overlap' => $this->overlapping];
    }

    /**
     * The loaded rows ordered by one key figure, descending; unknown values (no denominator, no samples) last, ties by
     * attempts and key.
     *
     * @return list<GroupRow>
     */
    public function sortedBy(string $sort): array
    {
        $value = static fn (Kpis $k): int|float|null => match ($sort) {
            'failed' => $k->failed,
            'attempt_failure_rate' => $k->attemptFailureRate(),
            'completion_failure_rate' => $k->completionFailureRate(),
            'retry_rate' => $k->retryRate(),
            'wait' => $k->wait->average,
            'queue_latency' => $k->queueLatency->average,
            'run' => $k->run->average,
            'memory' => $k->memory->average,
            'throughput' => $k->throughputPerMinute,
            default => $k->attempts(),
        };
        $rows = $this->rows;
        usort($rows, static function (GroupRow $a, GroupRow $b) use ($value): int {
            [$x, $y] = [$value($a->kpis), $value($b->kpis)];
            if (null === $x || null === $y) {
                return (null === $x) <=> (null === $y) ?: $b->kpis->attempts() <=> $a->kpis->attempts() ?: $a->key <=> $b->key;
            }

            return $y <=> $x ?: $b->kpis->attempts() <=> $a->kpis->attempts() ?: $a->key <=> $b->key;
        });

        return $rows;
    }

    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data) || !\is_string($data['dimension'] ?? null) || !\is_array($data['rows'] ?? null)) {
            throw new \UnexpectedValueException('Invalid group snapshot.');
        }
        $rows = [];
        foreach ($data['rows'] as $row) {
            if (!\is_array($row) || !\is_string($row[0] ?? null)) {
                throw new \UnexpectedValueException('Invalid group snapshot.');
            }
            $rows[] = new GroupRow($row[0], Kpis::fromArray($row[1] ?? null));
        }

        return new self($data['dimension'], $rows, Kpis::fromArray($data['totals'] ?? null), true === ($data['more'] ?? null), true === ($data['overlap'] ?? null));
    }
}
