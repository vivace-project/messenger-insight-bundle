<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;

/**
 * Observed scheduler runs derived from existing executions; no run table [tech-decisions/TD-070].
 *
 * Grouping by run id, then by trace id and transport (one line per message and target). The relevant state of a line
 * is the row with the highest attempt, then the latest finish, then the latest row; a later inbox skip never replaces
 * a known business state. Run status in this order: retrying (at least one line), unknown (an unclassifiable line),
 * failed (only final failures), partial (failures and other states), handled (a success, otherwise only skips),
 * skipped (only skips), unknown (nothing assignable). Every run is "observed" with unknown completeness: messages still
 * waiting, lost or never sent are missing, and pause skips are not executions. The scan is bounded; a run at its edge
 * may be incomplete.
 */
final class ScheduleHistoryProvider
{
    public const int DEFAULT_LIMIT = 50;
    public const int ROWS_PER_RUN = 20;

    public function __construct(
        private readonly Connection $connection,
        private readonly int $limit = self::DEFAULT_LIMIT,
    ) {
    }

    /**
     * Newest observed runs of a schedule or of one task, newest first.
     *
     * @return list<RunView>
     */
    public function runs(string $schedule, ?string $task = null, ?int $limit = null): array
    {
        $limit = max(1, min($limit ?? $this->limit, $this->limit));
        $sql = 'SELECT schedule_run_id, schedule_task_id, schedule_triggered_at, schedule_manual, trace_id, transport, attempt, outcome, skip_reason, finished_at, id'
            .' FROM messenger_execution WHERE schedule_name = ?'.(null === $task ? '' : ' AND schedule_task_id = ?')
            .' AND schedule_run_id IS NOT NULL ORDER BY schedule_triggered_at DESC, id DESC LIMIT '.($limit * self::ROWS_PER_RUN);
        $rows = $this->connection->fetchAllAssociative($sql, null === $task ? [$schedule] : [$schedule, $task]);
        $bounded = \count($rows) >= $limit * self::ROWS_PER_RUN;
        $runs = [];
        foreach ($rows as $row) {
            $id = self::uuid($row['schedule_run_id'] ?? null);
            if (null === $id) {
                continue;
            }
            $runs[$id][] = $row;
        }
        $views = [];
        foreach (\array_slice($runs, 0, $limit, true) as $runId => $runRows) {
            $views[] = $this->view((string) $runId, $schedule, $runRows, $bounded && $runId === array_key_last($runs));
        }

        return $views;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function view(string $runId, string $schedule, array $rows, bool $atScanEdge): RunView
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[self::text($row['trace_id'] ?? null).'|'.self::text($row['transport'] ?? null)][] = $row;
        }
        $states = array_map(self::lineState(...), array_values($lines));
        $first = $rows[0];
        $triggered = $this->connection->convertToPHPValue($first['schedule_triggered_at'] ?? null, UtcDateTimeMsType::NAME);

        return new RunView(
            $runId,
            $schedule,
            self::text($first['schedule_task_id'] ?? null),
            \in_array($first['schedule_manual'] ?? false, [true, 1, '1'], true),
            $triggered instanceof \DateTimeImmutable ? $triggered : null,
            self::aggregate($states),
            \count($lines),
            \count($rows),
            array_count_values($states),
            $atScanEdge,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function lineState(array $rows): string
    {
        $business = array_values(array_filter($rows, static fn (array $row): bool => !('skipped' === ($row['outcome'] ?? null) && 'inbox_duplicate' === ($row['skip_reason'] ?? null))));
        $candidates = [] === $business ? $rows : $business; // a later inbox skip never replaces a known state
        usort($candidates, static fn (array $a, array $b): int => [self::int($b['attempt'] ?? null), self::text($b['finished_at'] ?? null), self::int($b['id'] ?? null)] <=> [self::int($a['attempt'] ?? null), self::text($a['finished_at'] ?? null), self::int($a['id'] ?? null)]);
        $top = $candidates[0];
        // the same attempt finished at the same time with different outcomes: not reliably classifiable
        foreach (\array_slice($candidates, 1) as $other) {
            if (self::int($other['attempt'] ?? null) === self::int($top['attempt'] ?? null) && self::text($other['finished_at'] ?? null) === self::text($top['finished_at'] ?? null) && ($other['outcome'] ?? null) !== ($top['outcome'] ?? null)) {
                return 'unknown';
            }
        }

        return match ($top['outcome'] ?? null) {
            'handled' => 'handled',
            'retrying' => 'retrying',
            'failed' => 'failed',
            'skipped' => 'skipped',
            default => 'unknown',
        };
    }

    /**
     * @param list<string> $states
     */
    public static function aggregate(array $states): string
    {
        $count = array_count_values($states);

        return match (true) {
            [] === $states => 'unknown',
            isset($count['retrying']) => 'retrying',
            isset($count['unknown']) => 'unknown',
            ($count['failed'] ?? 0) === \count($states) => 'failed',
            isset($count['failed']) => 'partial',
            isset($count['handled']) => 'handled',
            default => 'skipped',
        };
    }

    private static function uuid(mixed $value): ?string
    {
        if (\is_string($value) && 16 === \strlen($value)) {
            return Uuid::fromBinary($value)->toRfc4122();
        }

        return \is_string($value) && Uuid::isValid($value) ? strtolower($value) : null;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : -1;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
