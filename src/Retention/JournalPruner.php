<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Retention;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockInterface;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\IsolatedEvents;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\AuditNotDurable;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\JournalPrunedEvent;
use Vivace\MessengerInsightBundle\Journal\ConnectionErrors;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Locking\LockUnavailable;
use Vivace\MessengerInsightBundle\Read\ExecutionCriteria;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Outcome and audit retention of the journal, and explicit manual pruning.
 *
 * Order of a run: validation, the global prune lock, lock and database checks, a durable independent audit entry (not
 * for a dry run), the protected scheduler runs, then per outcome IDs in bounded keyset batches, each deleted in short
 * statements of at most MAX_IDS_PER_DELETE ids, every statement after a confirmation of the lock. Before every further
 * batch the soft time budget is checked: a running batch is completed, then nothing more is deleted. No persistent
 * cursor; the next run continues with the remaining data. A lost lock or a failed DELETE ends the run and only
 * confirmed deletions are reported; a DELETE with an unconfirmed outcome is never repeated.
 *
 * Keep-per-task: the newest observed runs of every effective task identity (schedule name and task id), ordered by
 * schedule_triggered_at and then the run id, stay with all their executions, determined from the whole journal and not
 * from the filtered rows. Rows without a run id form no run. Only ignoreKeepPerTask lifts the protection.
 *
 * Orphans (only explicit): a task counts as orphaned only when its schedule is registered, resolved, has no task with
 * a dynamic message provider and no ambiguous task id, the task is missing from that definition and its last observed
 * run is older than the orphan minimum age [tech-decisions/TD-071].
 *
 * The caller authorizes (CLI or trusted application code); the actor comes from a trusted ActionContext.
 */
final class JournalPruner
{
    public const string LOCK_RESOURCE = 'prune';
    /** The protection is held in memory; a larger set is not determined reliably and nothing is deleted. */
    public const int MAX_PROTECTED_RUNS = 100_000;
    /** Ids per DELETE statement; a batch is deleted in several short statements, each after a confirmation of the lock. */
    public const int MAX_IDS_PER_DELETE = 1000;
    private const int SCAN_ROWS = 500;
    private const string TABLE = 'messenger_execution';
    private const string AUDIT_TABLE = 'messenger_audit';
    private const string ESCAPE = '!';
    private const string DATETIME = UtcDateTimeMsType::NAME;

    private readonly IsolatedEvents $events;

    /**
     * @param array<string, int>              $retention retention in seconds per outcome value
     * @param ?\Closure(): \DateTimeImmutable $clock     wall clock of the cutoffs (tests); default: the system clock
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly AuditWriter $audit,
        private readonly InsightLocks $locks,
        private readonly array $retention,
        private readonly int $auditRetention,
        private readonly int $keepPerTask,
        private readonly int $orphanMinAge,
        private readonly int $batchSize,
        private readonly int $maxBatchSize,
        private readonly int $maxRuntime,
        private readonly ?ScheduleInspector $schedules = null,
        private readonly float $journalStepBudget = 7.0,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->events = new IsolatedEvents($dispatcher, $logger);
    }

    /**
     * @throws InvalidPruneRequest when an option does not fit the configuration (before anything is read or deleted)
     */
    public function prune(PruneRequest $request, ActionContext $context): PruneResult
    {
        $start = hrtime(true);
        $batch = $request->batchSize ?? $this->batchSize;
        if ($batch > $this->maxBatchSize) {
            throw new InvalidPruneRequest('batch-size', 'above_maximum');
        }
        if ($request->orphans && null === $this->schedules) {
            throw new InvalidPruneRequest('orphans', 'scheduler_unavailable');
        }
        $keep = $request->ignoreKeepPerTask ? 0 : ($request->keepPerTask ?? $this->keepPerTask);
        $progress = new PruneProgress($start, $request->maxRuntime ?? $this->maxRuntime);
        $now = null === $this->clock ? Time::now() : ($this->clock)();

        if ($request->dryRun) {
            return $this->execute($request, $keep, $batch, $now, $progress, null, null);
        }

        $store = $this->locks->storeInfo();
        if (!$store->usable()) {
            return self::refused('lock_unavailable', $progress);
        }
        if ($store->expiring() && $this->journalStepBudget >= $this->locks->lease()) {
            return self::refused('lease_not_safe', $progress); // every step between two confirmations below the lease
        }
        try {
            $lock = $this->locks->acquire(self::LOCK_RESOURCE, 0.0);
        } catch (LockUnavailable) {
            return self::refused('lock_unavailable', $progress);
        }
        if (null === $lock) {
            return self::refused('prune_running', $progress);
        }
        try {
            if (!$this->locks->confirm($lock)) {
                return self::refused('lock_lost', $progress);
            }
            if ($this->connection->isTransactionActive()) {
                return self::refused('transaction_open', $progress); // every DELETE must be its own short transaction
            }
            try {
                $actionId = $this->audit->begin('journal_prune', $context, 'journal', null, null, ['request' => $request->summary(), 'batch_size' => $batch, 'keep_per_task' => $keep]);
            } catch (AuditNotDurable) {
                return self::refused('audit_not_durable', $progress);
            } catch (\Throwable $e) {
                return self::refused('audit_unavailable', $progress, $e);
            }
            $result = $this->execute($request, $keep, $batch, $now, $progress, $lock, $actionId);
            $audit = $this->audit->complete($actionId, $result->status->auditStatus(), self::auditDetails($result), $this->logger);
            $this->events->dispatch(new JournalPrunedEvent($actionId, $result->status->value, $result->reason, $result->complete, $result->executions, $result->audit, $result->batches, $result->durationMs, $audit, $context->actorIdentifier, $context->source));
            $this->events->dispatch(new AdministrativeActionCompletedEvent($actionId, 'journal_prune', '', null, $result->status->value, $result->reason, $audit, false, ['executions' => $result->executionsTotal(), 'audit' => $result->audit, 'batches' => $result->batches], $context->actorIdentifier, $context->source));

            return $result->withAudit($actionId, $audit);
        } finally {
            $this->locks->release($lock);
        }
    }

    private function execute(PruneRequest $request, int $keep, int $batch, \DateTimeImmutable $now, PruneProgress $progress, ?LockInterface $lock, ?string $actionId): PruneResult
    {
        $scope = $request->effectiveScope();
        $protected = [];
        $orphans = [];
        if (PruneScope::Audit !== $scope) {
            $phase = $keep > 0 ? 'protection_unavailable' : 'orphans_unavailable';
            try {
                $tasks = $keep > 0 || $request->orphans ? $this->tasks() : [];
                $protected = $keep > 0 ? $this->protectedRuns($tasks, $keep, $lock) : [];
                $phase = 'orphans_unavailable';
                $orphans = $request->orphans ? $this->orphanTasks($tasks, $now, $lock) : [];
            } catch (ProtectionUnavailable $e) {
                return self::stopped($request, ActionStatus::Failed, $e->reason, $progress, \count($protected), $orphans);
            } catch (\Throwable $e) {
                // without a reliable protection or orphan classification nothing is deleted
                return self::stopped($request, ActionStatus::Failed, $phase, $progress, \count($protected), $orphans, $e);
            }
        }

        foreach ($this->passes($request, $scope, $now, $orphans) as [$outcome, $cutoff, $conditions, $params, $types]) {
            if (!$this->pass($outcome, $cutoff, $conditions, $params, $types, $batch, $protected, $progress, $lock, $actionId, $request->dryRun)) {
                break;
            }
        }

        if (null !== $progress->error) {
            $status = ActionStatus::Unknown === $progress->errorStatus ? ActionStatus::Unknown : ($progress->deleted() > 0 ? ActionStatus::Partial : ActionStatus::Failed);

            return self::stopped($request, $status, $progress->error, $progress, \count($protected), $orphans);
        }
        $reason = match (true) {
            $request->dryRun => 'dry_run',
            $progress->budgetReached => 'time_budget',
            $progress->deleted() > 0 => 'pruned',
            default => 'nothing_to_prune',
        };

        return new PruneResult(ActionStatus::Success, $reason, $request->dryRun, !$progress->budgetReached, $progress->executions, $progress->audit, $progress->batches, \count($protected), $progress->protectedExecutions, $orphans, $progress->durationMs());
    }

    /**
     * One keyset walk over the rows of an outcome (or of the audit table when $outcome is null) below the cutoff.
     *
     * @param list<string>                                  $conditions
     * @param list<mixed>                                   $params
     * @param list<ParameterType|ArrayParameterType|string> $types
     * @param array<string, true>                           $protected  binary run ids
     *
     * @return bool false when the run must stop (time budget, lost lock, error)
     */
    private function pass(?Outcome $outcome, \DateTimeImmutable $cutoff, array $conditions, array $params, array $types, int $batch, array $protected, PruneProgress $progress, ?LockInterface $lock, ?string $actionId, bool $dryRun): bool
    {
        $table = null === $outcome ? self::AUDIT_TABLE : self::TABLE;
        $column = null === $outcome ? 'created_at' : 'finished_at';
        $where = [$column.' < ?'];
        $values = [$cutoff];
        $kinds = [self::DATETIME];
        if (null !== $outcome) {
            array_unshift($where, 'outcome = ?');
            array_unshift($values, $outcome->value);
            array_unshift($kinds, ParameterType::STRING);
        } elseif (null !== $actionId) {
            $where[] = 'action_id <> ?';  // the entry of this run is never deleted by it
            $values[] = $actionId;
            $kinds[] = 'uuid';
        }
        $where = [...$where, ...$conditions];
        $values = [...$values, ...$params];
        $kinds = [...$kinds, ...$types];
        $select = null === $outcome ? 'id, created_at AS at, NULL AS run' : 'id, finished_at AS at, schedule_run_id AS run';
        $lastAt = null;
        $lastId = 0;

        while (true) {
            if ($progress->budgetExhausted()) {
                return false;
            }
            $keyset = null === $lastAt ? [] : ['('.$column.' > ? OR ('.$column.' = ? AND id > ?))'];
            try {
                $rows = $this->connection->fetchAllAssociative(
                    \sprintf('SELECT %s FROM %s WHERE %s ORDER BY %s, id LIMIT %d', $select, $table, implode(' AND ', [...$where, ...$keyset]), $column, $batch),
                    null === $lastAt ? $values : [...$values, $lastAt, $lastAt, $lastId],
                    null === $lastAt ? $kinds : [...$kinds, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
                );
            } catch (\Throwable $e) {
                $progress->stop(ActionStatus::Failed, 'select_failed', $e);

                return false;
            }
            if ([] === $rows) {
                return true;
            }
            $last = $rows[\count($rows) - 1];
            $lastAt = \is_scalar($last['at']) ? (string) $last['at'] : null;
            $lastId = is_numeric($last['id']) ? (int) $last['id'] : 0;
            $ids = [];
            foreach ($rows as $row) {
                if (\is_string($row['run']) && isset($protected[$row['run']])) {
                    ++$progress->protectedExecutions; // every execution of a protected run stays

                    continue;
                }
                $ids[] = is_numeric($row['id']) ? (int) $row['id'] : 0;
            }
            if ([] !== $ids) {
                if ($dryRun) {
                    $progress->count($outcome?->value, \count($ids));
                } else {
                    // at most MAX_IDS_PER_DELETE ids per statement: MySQL builds a range tree for the id list in every
                    // index (each secondary index carries the primary key); above its range optimizer memory it gives up
                    // and scans and locks the whole table
                    $confirmed = 0;
                    $stopped = null;
                    foreach (array_chunk($ids, self::MAX_IDS_PER_DELETE) as $chunk) {
                        if (null === $lock || !$this->locks->confirm($lock)) {
                            $stopped = [ActionStatus::Failed, 'lock_lost', null]; // no further DELETE without the lock
                            break;
                        }
                        try {
                            $confirmed += (int) (null === $outcome
                                // audit rows are updated on completion: the same rules again, selection and mutation stay consistent
                                ? $this->connection->executeStatement(
                                    \sprintf('DELETE FROM %s WHERE id IN (?) AND %s', $table, implode(' AND ', $where)),
                                    [$chunk, ...$values],
                                    [ArrayParameterType::INTEGER, ...$kinds],
                                )
                                // executions are never updated: the selected ids keep every rule of the selection
                                : $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (?)', $table), [$chunk], [ArrayParameterType::INTEGER]));
                        } catch (\Throwable $e) {
                            if (ConnectionErrors::lostDuringStatement($e)) {
                                // it may have been committed: never repeated or counted; the audit completion reconnects
                                ConnectionErrors::discard($this->connection);
                                $stopped = [ActionStatus::Unknown, 'delete_unconfirmed', $e];
                            } else {
                                $stopped = [ActionStatus::Failed, 'delete_failed', $e];
                            }
                            break;
                        }
                    }
                    if (null === $stopped || $confirmed > 0) {
                        $progress->count($outcome?->value, $confirmed); // only confirmed deletions
                    }
                    if (null !== $stopped) {
                        $progress->stop(...$stopped);

                        return false;
                    }
                }
            }
            if (\count($rows) < $batch) {
                return true;
            }
        }
    }

    /**
     * The passes of a run: per selected outcome with its cutoff and the execution filters, then the audit retention.
     *
     * @param list<array{schedule: string, task: ?string}> $orphans
     *
     * @return list<array{0: ?Outcome, 1: \DateTimeImmutable, 2: list<string>, 3: list<mixed>, 4: list<ParameterType|ArrayParameterType|string>}>
     */
    private function passes(PruneRequest $request, PruneScope $scope, \DateTimeImmutable $now, array $orphans): array
    {
        $passes = [];
        if (PruneScope::Audit !== $scope) {
            [$conditions, $params, $types] = $this->conditions($request, $orphans);
            foreach ([] === $request->outcomes ? Outcome::cases() : $request->outcomes as $outcome) {
                $age = $request->olderThan ?? ($request->orphans ? $this->orphanMinAge : $this->retention[$outcome->value]);
                $passes[] = [$outcome, $now->modify('-'.$age.' seconds'), $conditions, $params, $types];
            }
        }
        if (PruneScope::Executions !== $scope) {
            $passes[] = [null, $now->modify('-'.($request->olderThan ?? $this->auditRetention).' seconds'), [], [], []];
        }

        return $passes;
    }

    /**
     * @param list<array{schedule: string, task: ?string}> $orphans
     *
     * @return array{0: list<string>, 1: list<mixed>, 2: list<ParameterType|ArrayParameterType|string>}
     */
    private function conditions(PruneRequest $request, array $orphans): array
    {
        $c = [];
        $p = [];
        $t = [];
        if ([] !== $request->classes) {
            [$c[], $p[], $t[]] = ['message_class IN (?)', $request->classes, ArrayParameterType::STRING];
        }
        if ([] !== $request->transports) {
            $named = array_values(array_filter($request->transports, static fn (string $name): bool => PruneRequest::NO_TRANSPORT !== $name));
            $none = \count($named) !== \count($request->transports) ? "transport IS NULL OR transport = ''" : null;
            if ([] === $named) {
                $c[] = '('.$none.')';
            } else {
                [$c[], $p[], $t[]] = [null === $none ? 'transport IN (?)' : '(transport IN (?) OR '.$none.')', $named, ArrayParameterType::STRING];
            }
        }
        foreach ($request->tags as $tag) {
            [$c[], $p[], $t[]] = ["tag_path LIKE ? ESCAPE '".self::ESCAPE."'", '%|'.ExecutionCriteria::escape($tag).'|%', ParameterType::STRING];
        }
        foreach ($request->notTags as $tag) {
            [$c[], $p[], $t[]] = ["(tag_path IS NULL OR tag_path NOT LIKE ? ESCAPE '".self::ESCAPE."')", '%|'.ExecutionCriteria::escape($tag).'|%', ParameterType::STRING];
        }
        if ($request->excludeSchedules) {
            // the structured scheduler fields and the reserved tag
            [$c[], $p[], $t[]] = ["schedule_name IS NULL AND schedule_run_id IS NULL AND (tag_path IS NULL OR tag_path NOT LIKE ? ESCAPE '".self::ESCAPE."')", '%|schedule|%', ParameterType::STRING];
        }
        if (null !== $request->executionMode) {
            [$c[], $p[], $t[]] = ['execution_mode = ?', $request->executionMode->value, ParameterType::STRING];
        }
        if ([] !== $request->applicationVersions) {
            [$c[], $p[], $t[]] = ['application_version IN (?)', $request->applicationVersions, ArrayParameterType::STRING];
        }
        if ($request->orphans) {
            $tasks = array_values(array_filter($orphans, static fn (array $o): bool => null !== $o['task']));
            if ([] === $tasks) {
                $c[] = '1 = 0'; // no orphaned task: nothing to delete
            } else {
                $c[] = '('.implode(' OR ', array_fill(0, \count($tasks), '(schedule_name = ? AND schedule_task_id = ?)')).')';
                foreach ($tasks as $task) {
                    [$p[], $t[]] = [$task['schedule'], ParameterType::STRING];
                    [$p[], $t[]] = [$task['task'], ParameterType::STRING];
                }
            }
        }

        return [$c, $p, $t];
    }

    /**
     * The effective task identities of the journal (index idx_mi_execution_keep).
     *
     * @return list<array{schedule: string, task: ?string}>
     */
    private function tasks(): array
    {
        $tasks = [];
        foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT DISTINCT schedule_name, schedule_task_id FROM %s WHERE schedule_name IS NOT NULL', self::TABLE)) as $row) {
            if (\is_string($row['schedule_name'])) {
                $tasks[] = ['schedule' => $row['schedule_name'], 'task' => \is_string($row['schedule_task_id']) ? $row['schedule_task_id'] : null];
            }
        }

        return $tasks;
    }

    /**
     * The newest $keep observed runs of every task: ordered by schedule_triggered_at and then the run id (UUIDv7,
     * deterministic for equal trigger times). Runs without a trigger time cannot be ordered and stay protected.
     *
     * @param list<array{schedule: string, task: ?string}> $tasks
     * @param ?LockInterface                               $lock  confirmed between the tasks (a long protection phase keeps it)
     *
     * @return array<string, true> binary run ids
     */
    private function protectedRuns(array $tasks, int $keep, ?LockInterface $lock): array
    {
        $protected = [];
        foreach ($tasks as $task) {
            $this->keepLock($lock);
            [$scope, $params, $types] = self::taskScope($task);
            $runs = [];
            $bound = null;
            $lastAt = null;
            $lastId = 0;
            do {
                $keyset = null === $lastAt ? '' : ' AND (schedule_triggered_at < ? OR (schedule_triggered_at = ? AND id < ?))';
                $rows = $this->connection->fetchAllAssociative(
                    \sprintf('SELECT id, schedule_run_id AS run, schedule_triggered_at AS at FROM %s WHERE %s AND schedule_triggered_at IS NOT NULL%s ORDER BY schedule_triggered_at DESC, id DESC LIMIT %d', self::TABLE, $scope, $keyset, self::SCAN_ROWS),
                    null === $lastAt ? $params : [...$params, $lastAt, $lastAt, $lastId],
                    null === $lastAt ? $types : [...$types, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
                );
                foreach ($rows as $row) {
                    $at = \is_scalar($row['at']) ? (string) $row['at'] : '';
                    if (null !== $bound && $at < $bound) {
                        break 2; // every run at or after the boundary is known
                    }
                    if (\is_string($row['run']) && !isset($runs[$row['run']])) {
                        $runs[$row['run']] = $at;
                        if (\count($runs) === $keep) {
                            $bound = $at;
                        }
                    }
                }
                $last = [] === $rows ? null : $rows[\count($rows) - 1];
                $lastAt = null === $last ? null : (\is_scalar($last['at']) ? (string) $last['at'] : null);
                $lastId = null === $last ? 0 : (is_numeric($last['id']) ? (int) $last['id'] : 0);
            } while (self::SCAN_ROWS === \count($rows) && null !== $lastAt);

            uksort($runs, static fn (string $a, string $b): int => [$runs[$b], $b] <=> [$runs[$a], $a]);
            foreach (\array_slice(array_keys($runs), 0, $keep) as $run) {
                $protected[$run] = true;
            }
            foreach ($this->connection->fetchFirstColumn(\sprintf('SELECT DISTINCT schedule_run_id FROM %s WHERE %s AND schedule_triggered_at IS NULL AND schedule_run_id IS NOT NULL LIMIT %d', self::TABLE, $scope, self::MAX_PROTECTED_RUNS + 1), $params, $types) as $run) {
                if (\is_string($run)) {
                    $protected[$run] = true;
                }
            }
            if (\count($protected) > self::MAX_PROTECTED_RUNS) {
                throw new ProtectionUnavailable('protection_set_too_large');
            }
        }

        return $protected;
    }

    /**
     * Tasks whose absence is proven against a successfully resolved, static and unambiguous definition and whose last
     * observed run is older than the orphan minimum age. Unregistered schedules, provider errors, dynamic message
     * providers and ambiguous ids are no proof of removal.
     *
     * @param list<array{schedule: string, task: ?string}> $tasks
     * @param ?LockInterface                               $lock  confirmed between the tasks
     *
     * @return list<array{schedule: string, task: ?string}>
     */
    private function orphanTasks(array $tasks, \DateTimeImmutable $now, ?LockInterface $lock): array
    {
        if (null === $this->schedules) {
            throw new ProtectionUnavailable('orphans_unavailable');
        }
        $views = [];
        foreach ($this->schedules->inspect() as $view) {
            $views[$view->name] = $view;
        }
        $limit = $now->modify('-'.$this->orphanMinAge.' seconds');
        $orphans = [];
        foreach ($tasks as $task) {
            $view = $views[$task['schedule']] ?? null;
            if (null === $task['task'] || null === $view || !$view->provesTaskAbsence() || null !== $view->task($task['task'])) {
                continue;
            }
            $this->keepLock($lock);
            [$scope, $params, $types] = self::taskScope($task);
            // the last trigger from the index idx_mi_execution_keep; only rows without a trigger time need the table
            $last = $this->connection->fetchOne(\sprintf('SELECT MAX(schedule_triggered_at) FROM %s WHERE %s', self::TABLE, $scope), $params, $types);
            $last ??= $this->connection->fetchOne(\sprintf('SELECT MAX(finished_at) FROM %s WHERE %s', self::TABLE, $scope), $params, $types);
            $last = \is_string($last) ? $this->connection->convertToPHPValue($last, self::DATETIME) : null;
            if ($last instanceof \DateTimeImmutable && $last < $limit) {
                $orphans[] = $task;
            }
        }

        return $orphans;
    }

    /**
     * A real run confirms its lock between the protection queries; a lost lock ends the run before any DELETE.
     */
    private function keepLock(?LockInterface $lock): void
    {
        if (null !== $lock && !$this->locks->confirm($lock)) {
            throw new ProtectionUnavailable('lock_lost');
        }
    }

    /**
     * @param array{schedule: string, task: ?string} $task
     *
     * @return array{0: string, 1: list<string>, 2: list<ParameterType>}
     */
    private static function taskScope(array $task): array
    {
        return null === $task['task']
            ? ['schedule_name = ? AND schedule_task_id IS NULL', [$task['schedule']], [ParameterType::STRING]]
            : ['schedule_name = ? AND schedule_task_id = ?', [$task['schedule'], $task['task']], [ParameterType::STRING, ParameterType::STRING]];
    }

    private static function refused(string $reason, PruneProgress $progress, ?\Throwable $error = null): PruneResult
    {
        return new PruneResult(ActionStatus::Failed, $reason, false, false, durationMs: $progress->durationMs(), details: null === $error ? [] : ['error_class' => $error::class]);
    }

    /**
     * @param list<array{schedule: string, task: ?string}> $orphans
     */
    private static function stopped(PruneRequest $request, ActionStatus $status, string $reason, PruneProgress $progress, int $protectedRuns, array $orphans, ?\Throwable $error = null): PruneResult
    {
        $class = null === $error ? $progress->errorClass : $error::class;

        return new PruneResult($status, $reason, $request->dryRun, false, $progress->executions, $progress->audit, $progress->batches, $protectedRuns, $progress->protectedExecutions, $orphans, $progress->durationMs(), details: null === $class ? [] : ['error_class' => $class]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function auditDetails(PruneResult $result): array
    {
        return [
            'status' => $result->status->value,
            'reason' => $result->reason,
            'complete' => $result->complete,
            'executions' => $result->executions,
            'audit' => $result->audit,
            'batches' => $result->batches,
            'protected_runs' => $result->protectedRuns,
            'protected_executions' => $result->protectedExecutions,
            'orphan_tasks' => \count($result->orphanTasks),
            'duration_ms' => $result->durationMs,
        ] + $result->details;
    }
}
