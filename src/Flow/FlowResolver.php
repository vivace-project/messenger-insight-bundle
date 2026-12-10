<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Flow;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Read service for observed flows: loads lean journal projections by the native
 * correlation id, groups logical messages by native message id (or trace without message id), folds the observed
 * attempts and resolves the native causation relationships. No dependency on the admin, no payloads, stack traces, error
 * details or handler results.
 *
 * Bounded: at most 200 related journal rows per query (separate limit), at most 200 logical nodes and
 * depth 30 (configurable only lower); every reached limit is reported. Missing parents become placeholders,
 * several roots are allowed, cycles are detected and not expanded again, ambiguous identities are flagged. Without a
 * native correlation id no complete flow is resolved: only the executions of the same logical message are shown.
 * Queries use the existing indexes on correlation_id, message_id and trace_id, ordered by the primary key.
 */
final class FlowResolver
{
    public const int MAX_NODES = 200;
    public const int MAX_DEPTH = 30;
    public const int MAX_RELATED = 200;
    private const string TABLE = 'messenger_execution';
    private const string COLUMNS = 'id, execution_id, trace_id, attempt, message_class, label, outcome, message_id, causation_id, correlation_id, transport';

    public function __construct(
        private readonly Connection $connection,
        private readonly int $maxNodes = self::MAX_NODES,
        private readonly int $maxDepth = self::MAX_DEPTH,
        private readonly int $maxRelated = self::MAX_RELATED,
    ) {
    }

    public function forExecution(string $executionId): Flow
    {
        if (!Uuid::isValid($executionId)) {
            return new Flow(null, [], 0, false, false, false, 0, null, 'not_found');
        }
        $current = $this->rows('execution_id = ?', Uuid::fromString($executionId), 'uuid', 1);
        if ([] === $current) {
            return new Flow(null, [], 0, false, false, false, 0, $executionId, 'not_found');
        }
        $row = $current[0];
        if (null === $row['correlation_id']) {
            // no native correlation: only the executions of the same logical message, no flow reconstruction
            $rows = null !== $row['message_id']
                ? $this->rows('message_id = ?', $row['message_id'], 'string', $this->maxRelated + 1)
                : $this->rows('trace_id = ?', Uuid::fromString($row['trace_id']), 'uuid', $this->maxRelated + 1);

            return $this->build($this->bounded($rows, $row), null, strtolower($executionId), \count($rows) > $this->maxRelated, 'no_correlation');
        }

        return $this->forCorrelation($row['correlation_id'], strtolower($executionId), $row);
    }

    /**
     * @param array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id: ?string, transport: ?string}|null $currentRow
     */
    public function forCorrelation(string $correlationId, ?string $currentExecutionId = null, ?array $currentRow = null): Flow
    {
        $rows = $this->rows('correlation_id = ?', $correlationId, 'string', $this->maxRelated + 1);

        return $this->build($this->bounded($rows, $currentRow), $correlationId, $currentExecutionId, \count($rows) > $this->maxRelated);
    }

    /**
     * Builds the flow from journal projections ordered by journal id (pure, without database access).
     *
     * @param list<array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id?: ?string, transport: ?string}> $rows
     */
    public function build(array $rows, ?string $correlationId, ?string $currentExecutionId, bool $relatedLimitReached, ?string $reason = null): Flow
    {
        $state = new FlowBuildState();

        /** @var array<string, list<array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id?: ?string, transport: ?string}>> $groups */
        $groups = [];
        foreach ($rows as $row) {
            $groups[null !== $row['message_id'] && '' !== $row['message_id'] ? 'm:'.$row['message_id'] : 't:'.$row['trace_id']][] = $row;
        }
        $parents = [];
        $ambiguous = [];
        $children = [];
        $selfCaused = [];
        foreach ($groups as $key => $group) {
            $causations = array_values(array_unique(array_filter(array_column($group, 'causation_id'), static fn (?string $c): bool => null !== $c && '' !== $c)));
            $classes = array_unique(array_column($group, 'message_class'));
            $ambiguous[$key] = \count($causations) > 1 || \count($classes) > 1;
            $parent = [] === $causations ? null : 'm:'.$causations[0];
            if (null !== $parent && $parent !== $key) {
                $parents[$key] = $parent;
                $children[$parent][] = $key;
            } elseif (null !== $parent) {
                $selfCaused[$key] = true; // a message caused by itself: a cycle of length one
            }
        }
        foreach ($parents as $parent) {
            $groups[$parent] ??= []; // referenced but not observed: placeholder
        }

        $roots = [];
        foreach (array_keys($groups) as $key) {
            if (!isset($parents[$key])) {
                $node = $this->expand($state, $key, $groups, $children, $ambiguous, $currentExecutionId, 1);
                if (null !== $node) {
                    if (isset($selfCaused[$key])) {
                        $node->cycle = true;
                        ++$state->cycles;
                    }
                    $roots[] = $node;
                }
            }
        }
        // nodes that only belong to cycles have no root: each such cycle becomes a root of its own (nodes cut off by
        // the depth or node limit do reach a root and are not cycles)
        foreach (array_keys($groups) as $key) {
            if (!isset($state->visited[$key]) && !$state->nodeLimit && self::inCycle($key, $parents)) {
                // counted once by the marker where the cycle closes
                $node = $this->expand($state, $key, $groups, $children, $ambiguous, $currentExecutionId, 1);
                if (null !== $node) {
                    $node->cycle = true;
                    $roots[] = $node;
                }
            }
        }
        // keep the current node when a limit cut it off
        if (null !== $currentExecutionId) {
            foreach ($groups as $key => $group) {
                if (!isset($state->visited[$key]) && \in_array($currentExecutionId, array_column($group, 'execution_id'), true)) {
                    $node = $this->node($key, $group, $ambiguous[$key] ?? false, $currentExecutionId);
                    $node->childrenTruncated = isset($children[$key]);
                    $roots[] = $node;
                    ++$state->nodes;
                }
            }
        }

        return new Flow($correlationId, $roots, $state->nodes, $relatedLimitReached, $state->nodeLimit, $state->depthLimit, $state->cycles, $currentExecutionId, $reason);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $groups
     * @param array<string, list<string>>               $children
     * @param array<string, bool>                       $ambiguous
     */
    private function expand(FlowBuildState $state, string $key, array $groups, array $children, array $ambiguous, ?string $current, int $depth): ?FlowNode
    {
        if ($state->nodes >= $this->maxNodes) {
            $state->nodeLimit = true;

            return null;
        }
        ++$state->nodes;
        $state->visited[$key] = true;
        $node = $this->node($key, $groups[$key] ?? [], $ambiguous[$key] ?? false, $current);
        foreach ($children[$key] ?? [] as $child) {
            if (isset($state->visited[$child])) {
                ++$state->cycles; // reached again: shown as cycle marker, not expanded a second time
                $marker = $this->node($child, $groups[$child] ?? [], $ambiguous[$child] ?? false, $current);
                $marker->cycle = true;
                $node->children[] = $marker;
                continue;
            }
            if ($depth >= $this->maxDepth) {
                $state->depthLimit = true;
                $node->childrenTruncated = true;
                break;
            }
            $childNode = $this->expand($state, $child, $groups, $children, $ambiguous, $current, $depth + 1);
            if (null === $childNode) {
                $node->childrenTruncated = true;
                break;
            }
            $node->children[] = $childNode;
        }

        return $node;
    }

    /**
     * @param list<array<string, mixed>> $group
     */
    private function node(string $key, array $group, bool $ambiguous, ?string $current): FlowNode
    {
        $messageId = str_starts_with($key, 'm:') ? substr($key, 2) : null;
        if ([] === $group) {
            return new FlowNode($key, $messageId, null, null, 'unknown', false, 0, null, [], [], null, true, false);
        }
        $branches = [];
        $attempts = null;
        $label = null;
        $retried = false;
        foreach ($group as $row) {
            $outcome = \is_string($row['outcome']) ? $row['outcome'] : 'unknown';
            $branches[\is_string($row['transport']) ? $row['transport'] : ''][] = $outcome;
            $retried = $retried || 'retrying' === $outcome;
            if (\is_int($row['attempt'])) {
                $attempts = max($attempts ?? 0, $row['attempt']);
            }
            $label = \is_string($row['label']) ? $row['label'] : $label;
        }
        $outcomes = array_values(array_unique(array_map(self::branchOutcome(...), $branches)));
        $last = $group[array_key_last($group)];

        return new FlowNode(
            $key,
            $messageId,
            \is_string($last['message_class']) ? $last['message_class'] : null,
            $label,
            1 === \count($outcomes) ? $outcomes[0] : ([] === $outcomes ? 'unknown' : 'partial'),
            $retried,
            \count($group),
            $attempts,
            array_values(array_filter(array_keys($branches), static fn (string $t): bool => '' !== $t)),
            array_values(array_unique(array_filter(array_column($group, 'trace_id'), is_string(...)))),
            \is_string($last['execution_id']) ? $last['execution_id'] : null,
            false,
            null !== $current && \in_array($current, array_column($group, 'execution_id'), true),
            $ambiguous,
        );
    }

    /**
     * Whether $key itself belongs to a causation cycle (following the parents leads back to $key). Nodes that only hang
     * below a cycle are expanded under their cycle member.
     *
     * @param array<string, string> $parents
     */
    private static function inCycle(string $key, array $parents): bool
    {
        $seen = [];
        $current = $key;
        while (isset($parents[$current]) && !isset($seen[$current])) {
            $seen[$current] = true;
            $current = $parents[$current];
            if ($current === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Outcome of the last relevant processing of a branch: a skip never overrides an earlier business outcome.
     *
     * @param list<string> $outcomes
     */
    private static function branchOutcome(array $outcomes): string
    {
        foreach (array_reverse($outcomes) as $outcome) {
            if ('skipped' !== $outcome) {
                return $outcome;
            }
        }

        return 'skipped';
    }

    /**
     * @param list<array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id: ?string, transport: ?string}> $rows
     * @param array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id: ?string, transport: ?string}|null  $current
     *
     * @return list<array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id: ?string, transport: ?string}>
     */
    private function bounded(array $rows, ?array $current): array
    {
        $rows = \array_slice($rows, 0, $this->maxRelated);
        if (null !== $current && !\in_array($current['execution_id'], array_column($rows, 'execution_id'), true)) {
            $rows[] = $current; // the current execution stays visible beyond the related limit
        }

        return $rows;
    }

    /**
     * @return list<array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, correlation_id: ?string, transport: ?string}>
     */
    private function rows(string $where, mixed $value, string $type, int $limit): array
    {
        $result = [];
        $sql = 'SELECT '.self::COLUMNS.' FROM '.self::TABLE.' WHERE '.$where.' ORDER BY id ASC LIMIT '.max(1, $limit);
        foreach ($this->connection->fetchAllAssociative($sql, [$value], [$type]) as $row) {
            $row = array_change_key_case($row, \CASE_LOWER);
            $execution = $this->connection->convertToPHPValue($row['execution_id'] ?? null, 'uuid');
            $trace = $this->connection->convertToPHPValue($row['trace_id'] ?? null, 'uuid');
            if (!$execution instanceof Uuid || !$trace instanceof Uuid) {
                continue;
            }
            $result[] = [
                'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
                'execution_id' => $execution->toRfc4122(),
                'trace_id' => $trace->toRfc4122(),
                'attempt' => is_numeric($row['attempt'] ?? null) ? (int) $row['attempt'] : null,
                'message_class' => \is_string($row['message_class'] ?? null) ? $row['message_class'] : '',
                'label' => \is_string($row['label'] ?? null) ? $row['label'] : null,
                'outcome' => \is_string($row['outcome'] ?? null) ? $row['outcome'] : 'unknown',
                'message_id' => \is_string($row['message_id'] ?? null) ? $row['message_id'] : null,
                'causation_id' => \is_string($row['causation_id'] ?? null) ? $row['causation_id'] : null,
                'correlation_id' => \is_string($row['correlation_id'] ?? null) ? $row['correlation_id'] : null,
                'transport' => \is_string($row['transport'] ?? null) ? $row['transport'] : null,
            ];
        }

        return $result;
    }
}
