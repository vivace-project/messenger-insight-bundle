<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;

/**
 * The WHERE clause of an ExecutionFilter, shared by the list, the KPIs and the statistics so that all views count
 * the same executions [tech-decisions/TD-093]. Parametrized only; binary UUID columns with the binary encoding of the
 * write path (Doctrine type uuid), the
 * UTC millisecond type for times, LIKE with escaped wildcards and an explicit escape character.
 *
 * @internal
 */
final readonly class ExecutionCriteria
{
    private const string ESCAPE = '!';
    /** the Doctrine type of the write path: the same binary encoding on every platform */
    private const string UUID = 'uuid';

    /**
     * @param list<string>                                  $conditions
     * @param list<mixed>                                   $params
     * @param list<ParameterType|ArrayParameterType|string> $types
     */
    private function __construct(
        public array $conditions,
        public array $params,
        public array $types,
    ) {
    }

    /**
     * @param string $alias table alias including the dot, or '' for the bare table
     */
    public static function of(ExecutionFilter $filter, string $alias = ''): self
    {
        $c = [];
        $p = [];
        $t = [];
        $add = static function (string $sql, mixed $value, ParameterType|ArrayParameterType|string $type) use (&$c, &$p, &$t): void {
            $c[] = $sql;
            $p[] = $value;
            $t[] = $type;
        };
        $col = static fn (string $name): string => $alias.$name;

        if (null !== $filter->period->from) {
            $add($col('finished_at').' >= ?', $filter->period->from, UtcDateTimeMsType::NAME);
        }
        if (null !== $filter->period->until) {
            $add($col('finished_at').' < ?', $filter->period->until, UtcDateTimeMsType::NAME);
        }
        if ([] !== $filter->outcomes) {
            $add($col('outcome').' IN (?)', $filter->outcomes, ArrayParameterType::STRING);
        }
        if ([] !== $filter->messageClasses) {
            $add($col('message_class').' IN (?)', $filter->messageClasses, ArrayParameterType::STRING);
        }
        if ([] !== $filter->transports) {
            // synchronous executions have no transport (NULL; '' from older writers)
            $named = array_values(array_filter($filter->transports, static fn (string $t): bool => '' !== $t));
            $none = \count($named) !== \count($filter->transports);
            if ([] === $named) {
                $c[] = '('.$col('transport').' IS NULL OR '.$col('transport')." = '')"; // no parameter
            } elseif ($none) {
                $add('('.$col('transport').' IN (?) OR '.$col('transport').' IS NULL OR '.$col('transport')." = '')", $named, ArrayParameterType::STRING);
            } else {
                $add($col('transport').' IN (?)', $named, ArrayParameterType::STRING);
            }
        }
        if (null !== $filter->tag) {
            // tag_path holds every hierarchical prefix between delimiters: a tag matches itself and its subtree
            $add($col('tag_path')." LIKE ? ESCAPE '".self::ESCAPE."'", '%|'.self::escape($filter->tag).'|%', ParameterType::STRING);
        }
        if (null !== $filter->labelContains) {
            $add($col('label')." LIKE ? ESCAPE '".self::ESCAPE."'", '%'.self::escape($filter->labelContains).'%', ParameterType::STRING);
        }
        if (null !== $filter->errorClass) {
            $add($col('error_class').' = ?', $filter->errorClass, ParameterType::STRING);
        }
        if (null !== $filter->errorContains) {
            $add($col('error_message')." LIKE ? ESCAPE '".self::ESCAPE."'", '%'.self::escape($filter->errorContains).'%', ParameterType::STRING);
        }
        if (null !== $filter->traceId) {
            $add($col('trace_id').' = ?', Uuid::fromString($filter->traceId), self::UUID);
        }
        if (null !== $filter->correlationId) {
            $add($col('correlation_id').' = ?', $filter->correlationId, ParameterType::STRING);
        }
        if (null !== $filter->messageId) {
            $add($col('message_id').' = ?', $filter->messageId, ParameterType::STRING);
        }
        if (null !== $filter->workerId) {
            $add($col('worker_id').' = ?', Uuid::fromString($filter->workerId), self::UUID);
        }
        if (null !== $filter->workerPrefix) {
            $add($col('worker')." LIKE ? ESCAPE '".self::ESCAPE."'", self::escape($filter->workerPrefix).'%', ParameterType::STRING);
        }
        if (null !== $filter->minRunMs) {
            $add($col('run_ms').' >= ?', $filter->minRunMs, ParameterType::INTEGER);
        }
        if (null !== $filter->minAttempt) {
            $add($col('attempt').' >= ?', $filter->minAttempt, ParameterType::INTEGER);
        }
        foreach (['bus' => $filter->bus, 'execution_mode' => $filter->executionMode, 'application_version' => $filter->applicationVersion, 'schedule_name' => $filter->scheduleName, 'schedule_task_id' => $filter->scheduleTaskId, 'skip_reason' => $filter->skipReason] as $column => $value) {
            if (null !== $value) {
                $add($col($column).' = ?', $value, ParameterType::STRING);
            }
        }
        if (null !== $filter->scheduleRunId) {
            $add($col('schedule_run_id').' = ?', Uuid::fromString($filter->scheduleRunId), self::UUID);
        }

        return new self($c, $p, $t);
    }

    public function sql(): string
    {
        return [] === $this->conditions ? '1 = 1' : implode(' AND ', $this->conditions);
    }

    /**
     * @param list<mixed>                                   $params
     * @param list<ParameterType|ArrayParameterType|string> $types
     */
    public function with(string $condition, array $params, array $types): self
    {
        return new self([...$this->conditions, $condition], [...$this->params, ...$params], [...$this->types, ...$types]);
    }

    public static function escape(string $text): string
    {
        return strtr($text, [self::ESCAPE => self::ESCAPE.self::ESCAPE, '%' => self::ESCAPE.'%', '_' => self::ESCAPE.'_']);
    }
}
