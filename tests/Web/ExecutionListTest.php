<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Web;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Tests\Support\BackendClient;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * The keyset list in the native execution admin: page sizes 25/50/100 (default 50), forward and backward without
 * gaps or duplicates, a manipulated, foreign or filter-bound cursor visibly restarts at the first page, invalid and
 * expensive filters without a window are rejected, values are escaped; the detail with related limits and the flow.
 *
 * Proves [test-plan/TM-63, TM-64, TM-65, TM-76]
 */
final class ExecutionListTest extends InsightTestCase
{
    use BackendClient;
    use JournalRows;

    public function testKeysetPagesForwardAndBackwardWithoutGapsOrDuplicates(): void
    {
        $this->backend();
        $base = new \DateTimeImmutable('-1 hour');
        $ids = [];
        for ($i = 0; $i < 60; ++$i) {
            // pairs with the same finished_at: the id breaks the tie
            $ids[] = $this->record($base->modify('+'.intdiv($i, 2).' seconds'), label: 'row-'.$i);
        }
        $this->login('reader');
        $first = $this->get('/admin/messenger-insight/executions/list?limit=25');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(25, $this->rows($first));
        $seen = $this->labels($first);
        $page = $first;
        while (1 === $page->filter('a.page-link:contains("Ältere")')->count() && '#' !== $page->filter('a.page-link:contains("Ältere")')->attr('href')) {
            $page = $this->get((string) $page->filter('a.page-link:contains("Ältere")')->attr('href'));
            $seen = [...$seen, ...$this->labels($page)];
        }
        self::assertCount(60, $seen);
        self::assertSame(array_map(static fn (int $i): string => 'row-'.$i, range(59, 0, -1)), $seen, 'finished_at DESC, id DESC, no gap, no duplicate');
        $back = $this->get((string) $page->filter('a.page-link:contains("Neuere")')->attr('href'));
        self::assertSame(array_map(static fn (int $i): string => 'row-'.$i, range(34, 10, -1)), $this->labels($back), 'backward through the reversed query');

        self::assertCount(50, $this->rows($this->get('/admin/messenger-insight/executions/list')), 'default 50');
        $refused = $this->get('/admin/messenger-insight/executions/list?limit=250');
        self::assertStringContainsString('Seitengrösse', $refused->filter('.alert-danger')->text(), 'no page size 250: refused visibly');
        self::assertCount(60, $this->rows($this->get('/admin/messenger-insight/executions/list?limit=100')));
        self::assertCount(60, array_unique($ids));
    }

    public function testInvalidCursorsRestartVisiblyAtTheFirstPage(): void
    {
        $this->backend();
        $base = new \DateTimeImmutable('-1 hour');
        for ($i = 0; $i < 30; ++$i) {
            $this->record($base->modify('+'.$i.' seconds'), $i % 2 ? Outcome::Failed : Outcome::Handled, label: 'row-'.$i);
        }
        $this->login('reader');
        $page = $this->get('/admin/messenger-insight/executions/list?limit=25');
        $next = (string) $page->filter('a.page-link:contains("Ältere")')->attr('href');
        parse_str((string) parse_url($next, \PHP_URL_QUERY), $query);
        $cursor = $query['cursor'] ?? '';
        self::assertIsString($cursor);
        // a cursor of valid structure and the same filter, only the position changed: the signature no longer matches
        [$payload, $mac] = explode('.', $cursor);
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        \assert(\is_array($data));
        $forged = rtrim(strtr(base64_encode((string) json_encode(['f' => '2000-01-01 00:00:00.000', 'i' => 1] + $data)), '+/', '-_'), '=').'.'.$mac;
        foreach ([
            'forged position' => $forged,
            'manipulated' => ('A' === $cursor[0] ? 'B' : 'A').substr($cursor, 1),
            'non-canonical signature' => substr($cursor, 0, -1).strtr(substr($cursor, -1), 'AEIMQUYcgkosw048BFJNRVZdhlptx159', 'BFJNRVZdhlptx159AEIMQUYcgkosw048'),
            'malformed' => 'not-a-cursor',
            'other filter' => $cursor.'&outcome[]=failed',
        ] as $case => $value) {
            $result = $this->get('/admin/messenger-insight/executions/list?limit=25&cursor='.$value);
            self::assertSame(200, $this->httpStatus(), $case);
            self::assertSame(1, $result->filter('.callout-warning')->count(), $case.': rejected visibly');
            self::assertStringContainsString('Der Seitenlink passte nicht zu diesem Filter', $result->filter('.callout-warning')->text(), $case);
            self::assertSame('row-29', $this->labels($result)[0] ?? null, $case.': first page of the requested filter');
        }
        self::assertCount(5, $this->rows($this->get($next)), 'the valid cursor continues');
    }

    public function testInvalidAndExpensiveFiltersAreRejectedNeverIgnored(): void
    {
        $this->backend();
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'kept');
        $this->login('reader');
        foreach ([
            'outcome[]=nope' => 'Ergebnis',
            'trace=not-a-uuid' => 'Trace-ID',
            'period=all&label=kept' => 'Zeitraum', // the expensive filter needs a window with a start
            'min_attempt=0' => 'Mindestversuch',
            'from=2026-12-01&until=2026-11-01' => 'Bis',
            'period=century' => 'Zeitraum',
            'outcomes%5B%5D=failed' => 'outcomes', // an unknown parameter is never ignored
            'from=1900-01-01' => 'Von',
            'columns=everything' => 'Spalten',
            'period=30d&label=kept' => 'Zeitraum', // expensive filters allow at most seven days
            'from=2026-11-01T00:00&until=2026-11-08T00:00:01&tag=billing' => 'Zeitraum',
        ] as $query => $field) {
            $page = $this->get('/admin/messenger-insight/executions/list?'.$query);
            self::assertSame(200, $this->httpStatus(), $query);
            self::assertStringContainsString('Ungültiger Filter "'.$field.'"', $page->filter('.alert-danger')->text(), $query);
            self::assertCount(0, $this->rows($page), $query.': no rows of an ignored filter');
        }
        $page = $this->get('/admin/messenger-insight/executions/list?period=7d&label=ept');
        self::assertSame(['kept'], $this->labels($page), 'label contains within a window');
        self::assertStringContainsString('potenziell teurer Filter', $page->text());
        $page = $this->get('/admin/messenger-insight/executions/list?period=7d&columns=all');
        self::assertSame(['kept'], $this->labels($page), 'the optional columns change no filter');
        self::assertStringContainsString('Deployment', $page->filter('thead')->text(), 'the optional columns worker, bus, deployment, memory');
        self::assertStringContainsString('columns=all', (string) $page->filter('.btn-group a')->first()->attr('href'), 'kept when the page size changes');
        self::assertStringContainsString('columns=all', (string) $page->filter('.pagination a:contains("Erste Seite")')->attr('href'), 'kept while paging');
    }

    public function testTheSubmittedFilterFormFiltersWithoutEmptyFieldsAndFindsSynchronousExecutions(): void
    {
        $this->backend();
        $this->record(new \DateTimeImmutable('-3 minutes'), Outcome::Failed, label: 'async-failed');
        $this->record(new \DateTimeImmutable('-2 minutes'), Outcome::Handled, label: 'async-handled');
        $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed, label: 'sync-failed', transport: '');
        $this->login('reader');
        $browser = $this->browser;
        \assert(null !== $browser);
        $form = $this->get('/admin/messenger-insight/executions/list')->filter('form.card')->first()->form();
        foreach (['outcome[0]', 'outcome[2]'] as $box) { // handled, failed
            $field = $form->get($box);
            \assert($field instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField);
            $field->tick();
        }
        $page = $browser->submit($form); // every empty text field is sent as well
        self::assertSame(200, $this->httpStatus());
        self::assertSame(0, $page->filter('.alert-danger')->count());
        self::assertSame(['sync-failed', 'async-handled', 'async-failed'], $this->labels($page), 'empty fields filter nothing');
        $form = $page->filter('form.card')->first()->form();
        $form['transport[0]'] = '-';
        self::assertSame(['sync-failed'], $this->labels($browser->submit($form)), 'executions without transport (stored as NULL)');
        $form = $page->filter('form.card')->first()->form();
        $form['transport[0]'] = 'async';
        self::assertSame(['async-handled', 'async-failed'], $this->labels($browser->submit($form)));
    }

    public function testValuesAreEscapedAndTheDetailShowsRelatedLimitsAndJsonValues(): void
    {
        $this->backend();
        $trace = Uuid::v7();
        $first = $this->record(new \DateTimeImmutable('-3 minutes'), Outcome::Retrying, label: '<script>alert(1)</script>', trace: $trace, errorClass: 'RuntimeException', errorMessage: '<b>boom</b>', handlers: [['name' => 'App\\Handler', 'status' => 'failed', 'run_ms' => 3, 'error_class' => 'RuntimeException']]);
        $this->record(new \DateTimeImmutable('-2 minutes'), Outcome::Handled, trace: $trace, attempt: 2, payload: ['b' => 1, 'a' => [3, 2, 1], 'f' => 1.0]);
        $this->login('payload');
        $list = $this->get('/admin/messenger-insight/executions/list');
        self::assertStringNotContainsString('<script>alert(1)</script>', $this->body());
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $this->body());
        self::assertSame(1, $list->filter('td .badge.text-bg-warning:contains("2")')->count(), 'attempt from 2 as a badge');
        $detail = $this->get('/admin/messenger-insight/executions/'.$first.'/detail');
        self::assertSame(200, $this->httpStatus());
        self::assertStringNotContainsString('<b>boom</b>', $this->body());
        self::assertSame(2, $detail->filter('#mi-pane-trace .timeline-item')->count(), 'trace timeline of both attempts');
        self::assertSame(1, $detail->filter('#mi-pane-trace .timeline-item[aria-current]')->count(), 'the current attempt is marked');
        self::assertStringContainsString('App\\Handler', $detail->filter('#mi-pane-handlers')->text());
        $second = $detail->filter('#mi-pane-trace .timeline-item:not([aria-current]) a')->attr('href');
        $other = $this->get((string) $second);
        $json = $other->filter('#mi-pane-payload pre')->text();
        self::assertSame(['a' => [3, 2, 1], 'b' => 1, 'f' => 1.0], json_decode($json, true), 'fixed (sorted) key order; values, types and list order as stored');
        self::assertStringContainsString('1.0', $json, 'a float stays a float');

        $this->get('/admin/messenger-insight/executions/'.Uuid::v7()->toRfc4122().'/detail');
        self::assertSame(404, $this->httpStatus(), 'stale id');
        $this->get('/admin/messenger-insight/executions/not-a-uuid/detail');
        self::assertSame(404, $this->httpStatus());
    }

    public function testTheWorkerLinkOfTheDetailListsTheExecutionsOfThatWorker(): void
    {
        $this->backend();
        $worker = Uuid::v7();
        $id = $this->record(new \DateTimeImmutable('-2 hours'), label: 'mine', worker: 'host:12', workerId: $worker);
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'other', worker: 'host:123', workerId: Uuid::v7());
        $this->login('reader');
        $detail = $this->get('/admin/messenger-insight/executions/'.$id.'/detail');
        $link = (string) $detail->filter('a[href*="worker_id="]')->attr('href');
        self::assertStringContainsString('period=24h', $link, 'the cross-link stays within the window of the expensive worker id filter');
        $list = $this->get($link);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(0, $list->filter('.alert-danger')->count(), 'no refused filter');
        self::assertSame(['mine'], $this->labels($list), 'exactly the executions of this worker');
    }

    public function testRelatedQueriesShowTheirLimit(): void
    {
        $this->backend();
        $trace = Uuid::v7();
        $base = new \DateTimeImmutable('-1 hour');
        $last = '';
        for ($i = 0; $i < 201; ++$i) {
            $last = $this->record($base->modify('+'.$i.' seconds'), trace: $trace, attempt: $i + 1);
        }
        $this->login('reader');
        $detail = $this->get('/admin/messenger-insight/executions/'.$last.'/detail');
        self::assertStringContainsString('Nur 200 zugehörige Executions sind geladen', $detail->filter('#mi-pane-trace')->text(), 'no silent truncation');
        self::assertSame(200, $detail->filter('#mi-pane-trace .timeline-item')->count());
    }

    /**
     * @return Crawler the rows of the list table
     */
    private function rows(Crawler $page): Crawler
    {
        return $page->filter('form[action$="batch-delete"] tbody tr, .card tbody tr')->reduce(static fn (Crawler $row): bool => $row->filter('td')->count() > 3);
    }

    /**
     * @return list<string>
     */
    private function labels(Crawler $page): array
    {
        return array_values($this->rows($page)->each(static fn (Crawler $row): string => trim($row->filter('td')->eq(2)->filter('a, span')->first()->text())));
    }
}
