<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Read\ExecutionDetail;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\ExecutionRepository;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Read\ReadAccess;
use Vivace\MessengerInsightBundle\Read\RelatedExecutions;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * Public execution read service: keyset pages forwards and backwards with the id tie-breaker, cursors bound to the
 * filter and protected by an HMAC, the slim projection, exact and expensive filters with escaped wildcards, the
 * separately authorized detail with the payload right, bounded related queries.
 *
 * Proves [test-plan/TM-63, TM-64, TM-65, TM-110]
 */
final class ExecutionReadTest extends InsightTestCase
{
    use JournalRows;

    private const string NOW = '2026-12-03 12:00:00.000';

    public function testKeysetPagesForwardsAndBackwardsWithoutGapsOrDuplicates(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $base = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        for ($i = 0; $i < 60; ++$i) {
            // pairs with the identical finished_at: only the id decides between them
            $this->record(finishedAt: $base->modify('-'.intdiv($i, 2).' minutes'), messageClass: 'App\\Message\\M'.$i);
        }
        $filter = $this->filter();
        $seen = [];
        $page = $this->repository()->list($filter, null, 25);
        self::assertNull($page->previousCursor, 'the first page has no newer neighbor');
        $pages = [$page];
        while (null !== $page->nextCursor) {
            $page = $this->repository()->list($filter, $page->nextCursor, 25);
            $pages[] = $page;
        }
        foreach ($pages as $p) {
            foreach ($p->items as $item) {
                $seen[] = $item->id;
            }
        }
        self::assertSame([25, 25, 10], array_map(static fn ($p): int => \count($p->items), $pages));
        self::assertCount(60, array_unique($seen), 'no duplicate, no gap');
        $items = array_merge(...array_map(static fn ($p): array => $p->items, $pages));
        $keys = array_map(static fn ($i): string => $i->finishedAt->format('Y-m-d H:i:s.v').\sprintf('%012d', $i->id), $items);
        $sorted = $keys;
        rsort($sorted);
        self::assertSame($sorted, $keys, 'finished_at DESC, id DESC');
        $back = $this->repository()->list($filter, $pages[2]->previousCursor, 25);
        self::assertSame(array_map(static fn ($i): int => $i->id, $pages[1]->items), array_map(static fn ($i): int => $i->id, $back->items), 'backwards through the reversed query');
        self::assertNotNull($back->previousCursor);
        self::assertSame(array_map(static fn ($i): int => $i->id, $pages[0]->items), array_map(static fn ($i): int => $i->id, $this->repository()->list($filter, $back->previousCursor, 25)->items));
    }

    public function testCursorsAreBoundToTheFilterAndProtected(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $base = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        for ($i = 0; $i < 6; ++$i) {
            $this->record(finishedAt: $base->modify('-'.$i.' minutes'), outcome: 0 === $i % 2 ? Outcome::Handled : Outcome::Failed);
        }
        $first = $this->repository()->list($this->filter(), null, 2);
        $cursor = $first->nextCursor;
        self::assertNotNull($cursor);
        $other = $this->repository()->list($this->filter(['outcome' => ['failed']]), $cursor, 2);
        self::assertTrue($other->cursorRejected, 'a cursor of another filter is rejected');
        self::assertSame('failed', $other->items[0]->outcome, 'and the list restarts at its first page');
        [$payload, $mac] = explode('.', $cursor);
        $forged = $this->repository()->list($this->filter(), $payload.'.'.strrev($mac), 2);
        self::assertTrue($forged->cursorRejected, 'manipulated cursor');
        self::assertTrue($this->repository()->list($this->filter(), 'not a cursor', 2)->cursorRejected);
        self::assertFalse($this->repository()->list($this->filter(), $cursor, 2)->cursorRejected);
    }

    public function testExactAndExpensiveFiltersWithEscapedWildcards(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $base = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        $this->record(finishedAt: $base, label: 'Invoice 100% paid', tags: ['billing:invoice'], worker: 'web-1:42', transport: 'async');
        $this->record(finishedAt: $base, label: 'Invoice 100 paid', tags: ['billing'], worker: 'web_2:43', transport: '');
        $this->record(finishedAt: $base, label: 'Other', tags: ['billing-old'], worker: 'web-1:44', outcome: Outcome::Failed, errorClass: 'RuntimeException', errorMessage: 'lock_wait exceeded', attempt: 3, runMs: 900);
        $names = $this->labels(...);

        self::assertSame(['Invoice 100% paid'], $names(['label' => '100%']), 'LIKE wildcard % escaped');
        self::assertSame(['Invoice 100 paid', 'Invoice 100% paid'], $names(['tag' => 'billing']), 'a tag matches its subtree (not billing-old); same time: id DESC');
        self::assertSame(['Invoice 100% paid'], $names(['tag' => 'billing:invoice']));
        self::assertSame(['Invoice 100 paid'], $names(['worker' => 'web_']), 'LIKE wildcard _ escaped in the worker prefix');
        self::assertSame(['Invoice 100 paid'], $names(['transport' => '-']), 'synchronous executions without transport');
        self::assertCount(\count($names([])), $names(['transport' => ['']]), 'an empty value (empty form field) is no filter');
        self::assertSame(['Other'], $names(['error' => 'lock_w']));
        self::assertSame(['Other'], $names(['outcome' => ['failed', 'retrying'], 'min_attempt' => '2', 'min_run' => '500', 'error_class' => 'RuntimeException']));
    }

    public function testInvalidFiltersAreRejected(): void
    {
        $now = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        $zone = new \DateTimeZone('Europe/Zurich');
        $reasons = [];
        foreach ([
            ['outcome' => ['fail']], ['trace' => 'not-a-uuid'], ['tag' => 'Upper'], ['min_attempt' => '0'], ['min_run' => '-1'],
            ['mode' => 'parallel'], ['task' => 'x'], ['period' => 'ever'], ['from' => '2026-12-03', 'until' => '2026-12-02'],
            ['period' => 'all', 'label' => 'x'], ['class' => ['a', ['b']]], ['label' => str_repeat('x', 201)], ['from' => 'yesterday'],
            ['period' => '30d', 'tag' => 'billing'], ['from' => '2026-11-01T00:00', 'until' => '2026-11-08T00:00:01', 'error' => 'x'],
            ['from' => '2026-11-01T00:00', 'worker' => 'host'], ['period' => 'last-month', 'worker_id' => '01890a5d-ac96-774b-bcce-b302099a8057'],
        ] as $query) {
            try {
                ExecutionFilter::fromQuery($query, $now, $zone);
                $reasons[] = 'accepted';
            } catch (InvalidFilter $e) {
                $reasons[] = $e->field.':'.$e->reason;
            }
        }
        self::assertSame([
            'outcome:invalid_value', 'trace:invalid_uuid', 'tag:invalid_tag', 'min_attempt:below_one', 'min_run:not_an_integer',
            'mode:unknown_mode', 'task:task_without_schedule', 'period:unknown_period', 'until:until_not_after_from',
            'period:expensive_filter_needs_window', 'class:not_a_list', 'label:invalid_text', 'from:invalid_time',
            'period:expensive_window_too_long', 'period:expensive_window_too_long', 'period:expensive_window_too_long', 'period:expensive_window_too_long',
        ], $reasons);
        // at most seven times 24 hours for expensive filters; exact indexed identities stay unlimited
        self::assertTrue(ExecutionFilter::fromQuery(['from' => '2026-11-01T00:00', 'until' => '2026-11-08T00:00', 'label' => 'x'], $now, $zone)->isExpensive(), 'exactly seven days');
        self::assertFalse(ExecutionFilter::fromQuery(['period' => 'all', 'trace' => '01890a5d-ac96-774b-bcce-b302099a8057'], $now, $zone)->isExpensive(), 'an exact trace over the whole journal');
        self::assertTrue(ExecutionFilter::fromQuery(['label' => 'x'], $now, $zone)->isExpensive(), 'expensive filters with the default window are allowed');
    }

    public function testTheDetailNeedsThePayloadRightAndRelatedQueriesAreBounded(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $base = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        $trace = Uuid::v7();
        $with = $this->record(finishedAt: $base, trace: $trace, payload: ['secret' => 'card 4111'], handlers: [['handler' => 'App\\H', 'result' => 'ok']]);
        $none = $this->record(finishedAt: $base, trace: $trace);
        for ($i = 0; $i < 199; ++$i) {
            $this->record(finishedAt: $base->modify('-'.($i + 1).' seconds'), trace: $trace);
        }
        $hidden = $this->repository()->find($with, ReadAccess::withoutPayload());
        self::assertNotNull($hidden);
        self::assertSame([ExecutionDetail::PAYLOAD_HIDDEN, null], [$hidden->payloadState, $hidden->payload], 'stored but not visible without the right');
        self::assertSame('ok', \is_array($hidden->handlers[0] ?? null) ? ($hidden->handlers[0]['result'] ?? null) : null, 'handler details with the base right');
        $visible = $this->repository()->find($with, ReadAccess::withPayload());
        self::assertSame([ExecutionDetail::PAYLOAD_AVAILABLE, ['secret' => 'card 4111']], [$visible?->payloadState, $visible?->payload]);
        self::assertSame(ExecutionDetail::PAYLOAD_NOT_CAPTURED, $this->repository()->find($none, ReadAccess::withPayload())?->payloadState);
        self::assertNull($this->repository()->find(Uuid::v7()->toRfc4122(), ReadAccess::withPayload()));
        self::assertNull($this->repository()->find('not-a-uuid', ReadAccess::withPayload()));

        $related = $this->repository()->related(RelatedExecutions::TRACE, $trace->toRfc4122());
        self::assertSame([200, true], [\count($related->items), $related->limitReached], '201 rows: 200 shown, limit reported');
        self::assertFalse($this->repository()->related(RelatedExecutions::TRACE, $trace->toRfc4122(), 200)->items[0]->finishedAt > $related->items[199]->finishedAt, 'oldest first');
        self::assertSame([[], false], [$this->repository()->related(RelatedExecutions::RUN, 'not-a-uuid')->items, false]);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<?string>
     */
    private function labels(array $query): array
    {
        return array_map(static fn ($i): ?string => $i->label, $this->repository()->list($this->filter($query))->items);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function filter(array $query = []): ExecutionFilter
    {
        // a closed window: an open one ends at the real current time, so a fixed start would outgrow the limit of the expensive filters
        return ExecutionFilter::fromQuery($query + ['from' => '2026-12-01T00:00:00+00:00', 'until' => '2026-12-04T00:00:00+00:00'], new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')), new \DateTimeZone('UTC'));
    }

    private function repository(): ExecutionRepository
    {
        $repository = $this->service('mi_test.read.executions');
        \assert($repository instanceof ExecutionRepository);

        return $repository;
    }

    public function testTheWorkerIdFilterFindsTheExecutionsOfOneRegistryWorker(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $worker = Uuid::v7();
        $this->record(new \DateTimeImmutable('-2 minutes'), label: 'mine', worker: 'host:12', workerId: $worker);
        $this->record(new \DateTimeImmutable('-1 minute'), label: 'other', worker: 'host:123', workerId: Uuid::v7());
        $repository = $this->service('mi_test.read.executions');
        \assert($repository instanceof ExecutionRepository);
        $filter = ExecutionFilter::fromQuery(['period' => '24h', 'worker_id' => $worker->toRfc4122()], new \DateTimeImmutable(), new \DateTimeZone('UTC'));
        self::assertSame(['mine'], array_map(static fn ($i): ?string => $i->label, $repository->list($filter)->items), 'exact, not a prefix (host:12 vs host:123)');
        self::assertSame(['period' => '24h', 'worker_id' => $worker->toRfc4122()], $filter->toQuery());
        $this->expectException(InvalidFilter::class);
        ExecutionFilter::fromQuery(['period' => 'all', 'worker_id' => $worker->toRfc4122()], new \DateTimeImmutable(), new \DateTimeZone('UTC'));
    }
}
