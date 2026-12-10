<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Flow\Flow;
use Vivace\MessengerInsightBundle\Flow\FlowNode;
use Vivace\MessengerInsightBundle\Flow\FlowResolver;

/**
 * FlowResolver graph rules: missing parents, several roots,
 * fan-out, retries, skips, duplicates and ambiguous identities, cycles, node, depth and related limits.
 *
 * Proves [test-plan/TM-25]
 */
final class FlowResolverTest extends TestCase
{
    private int $id = 0;

    public function testAChainWithAMissingParentAndSeveralRoots(): void
    {
        $flow = $this->build([
            $this->row('m2', 'm1', 'handled'),
            $this->row('m3', 'm2', 'handled'),
            $this->row('m5', null, 'handled'),
        ], current: 'e-m3');
        self::assertCount(2, $flow->roots, 'missing parent as placeholder root plus an independent root');
        [$other, $placeholder] = $flow->roots; // observed roots first, placeholders for unobserved parents after them
        self::assertTrue($placeholder->placeholder);
        self::assertSame(['m1', 'unknown', 0], [$placeholder->messageId, $placeholder->outcome, $placeholder->executions]);
        self::assertSame('m2', $placeholder->children[0]->messageId);
        self::assertSame('m3', $placeholder->children[0]->children[0]->messageId);
        self::assertTrue($placeholder->children[0]->children[0]->current);
        self::assertSame('m5', $other->messageId);
        self::assertSame(4, $flow->nodes);
        self::assertTrue($flow->isComplete());
    }

    public function testFanOutRetriesAndSkipsAreFoldedPerBranch(): void
    {
        $flow = $this->build([
            $this->row('m1', null, 'retrying', 'a', 1),
            $this->row('m1', null, 'handled', 'a', 2),
            $this->row('m1', null, 'failed', 'b', 1),
            $this->row('m2', null, 'handled', 'a', 1),
            $this->row('m2', null, 'skipped', 'a', null),
            $this->row('m3', null, 'skipped', 'a', null),
        ]);
        [$fanOut, $skippedAfterHandled, $onlySkipped] = $flow->roots;
        self::assertSame(['partial', true, 3, 2, ['a', 'b']], [$fanOut->outcome, $fanOut->retried, $fanOut->executions, $fanOut->attempts, $fanOut->transports], 'mixed branches are partial; retry sign kept');
        self::assertSame('handled', $skippedAfterHandled->outcome, 'a skip never overrides an earlier business outcome');
        self::assertSame('skipped', $onlySkipped->outcome);
    }

    public function testMessagesWithoutNativeIdAreGroupedByTraceAndAmbiguousIdentitiesAreFlagged(): void
    {
        $flow = $this->build([
            $this->row(null, null, 'handled', trace: 't-1'),
            $this->row(null, null, 'retrying', trace: 't-2'),
            $this->row(null, null, 'handled', trace: 't-2'),
            $this->row('m1', null, 'handled'),
            $this->row('m2', 'm1', 'handled'),
            $this->row('m2', 'm9', 'handled'),
        ]);
        self::assertSame(['t:t-1', 't:t-2', 'm:m1'], array_map(static fn (FlowNode $n): string => $n->key, $flow->roots), 'an ambiguous message is placed under its first observed cause, no second placement');
        $m2 = $flow->roots[2]->children[0];
        self::assertTrue($m2->ambiguousParent, 'two different causation ids for one message id');
        self::assertSame(2, $m2->executions);
    }

    public function testCyclesAreDetectedAndNotExpandedTwice(): void
    {
        $flow = $this->build([
            $this->row('m1', 'm2', 'handled'),
            $this->row('m2', 'm1', 'handled'),
            $this->row('m3', 'm3', 'handled'),
        ]);
        self::assertGreaterThanOrEqual(2, $flow->cycles);
        self::assertSame(3, $flow->nodes, 'every message once, the cycle marker does not count as a node');
        $keys = array_map(static fn (FlowNode $n): string => $n->key, $flow->roots);
        sort($keys);
        self::assertSame(['m:m1', 'm:m3'], $keys);
        foreach ($flow->roots as $root) {
            self::assertTrue($root->cycle);
        }
        $m1 = 'm:m1' === $flow->roots[0]->key ? $flow->roots[0] : $flow->roots[1];
        self::assertTrue($m1->children[0]->children[0]->cycle, 'm1 reached again through m2: marker without expansion');
        self::assertSame([], $m1->children[0]->children[0]->children);
    }

    public function testTheNodeLimitIsReportedAndTheCurrentNodeIsKept(): void
    {
        $rows = [];
        for ($i = 1; $i <= 250; ++$i) {
            $rows[] = $this->row('m'.$i, null, 'handled');
        }
        $flow = $this->build($rows, current: 'e-m240');
        self::assertTrue($flow->nodeLimitReached);
        self::assertFalse($flow->isComplete());
        self::assertSame(201, $flow->nodes, '200 nodes plus the current node beyond the limit');
        $roots = $flow->roots;
        $last = end($roots);
        self::assertInstanceOf(FlowNode::class, $last);
        self::assertSame(['m240', true], [$last->messageId, $last->current]);
    }

    public function testTheDepthLimitIsReported(): void
    {
        $rows = [$this->row('m1', null, 'handled')];
        for ($i = 2; $i <= 40; ++$i) {
            $rows[] = $this->row('m'.$i, 'm'.($i - 1), 'handled');
        }
        $flow = $this->build($rows);
        self::assertTrue($flow->depthLimitReached);
        $depth = 0;
        $node = $flow->roots[0];
        while ([] !== $node->children) {
            $node = $node->children[0];
            ++$depth;
        }
        self::assertSame(29, $depth, 'depth 30 including the root');
        self::assertTrue($node->childrenTruncated);
    }

    public function testLimitsCanOnlyBeLowered(): void
    {
        $resolver = new FlowResolver(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), 2, 30);
        $flow = $resolver->build([$this->row('m1', null, 'handled'), $this->row('m2', null, 'handled'), $this->row('m3', null, 'handled')], null, null, false);
        self::assertSame([2, true], [$flow->nodes, $flow->nodeLimitReached]);
    }

    /**
     * @param list<array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, transport: ?string}> $rows
     */
    private function build(array $rows, ?string $current = null): Flow
    {
        return (new FlowResolver(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])))->build($rows, 'c-1', $current, false);
    }

    /**
     * @return array{id: int, execution_id: string, trace_id: string, attempt: ?int, message_class: string, label: ?string, outcome: string, message_id: ?string, causation_id: ?string, transport: ?string}
     */
    private function row(?string $message, ?string $causation, string $outcome, ?string $transport = 'async', ?int $attempt = 1, ?string $trace = null): array
    {
        ++$this->id;

        return [
            'id' => $this->id,
            'execution_id' => null === $message ? 'e-'.$this->id : ('e-'.$message.(1 === $this->idCount($message) ? '' : '-'.$this->id)),
            'trace_id' => $trace ?? 't-'.($message ?? $this->id),
            'attempt' => 'skipped' === $outcome ? null : $attempt,
            'message_class' => 'App\Message',
            'label' => null,
            'outcome' => $outcome,
            'message_id' => $message,
            'causation_id' => $causation,
            'transport' => $transport,
        ];
    }

    /** @var array<string, int> */
    private array $counts = [];

    private function idCount(string $message): int
    {
        return $this->counts[$message] = ($this->counts[$message] ?? 0) + 1;
    }
}
