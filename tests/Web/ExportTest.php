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
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Tests\Support\BackendClient;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * Backend exports: the three execution formats with the filter of the list, the list columns and every id but never
 * the payload, handler results or error details (also with the payload right), formula injection protection, the
 * export right, POST with CSRF, the limit page and the explicitly limited export, one audit summary per export written
 * before the first byte, the audit export (CSV, JSON) and the statistics CSV with its separately computed total.
 *
 * Proves [test-plan/TM-77]
 */
final class ExportTest extends InsightTestCase
{
    use BackendClient;
    use JournalRows;

    public function testTheThreeFormatsFollowTheFilterAndLeaveOutProtectedData(): void
    {
        $this->backend();
        $at = new \DateTimeImmutable('-1 hour');
        $this->record($at, Outcome::Failed, label: '=HYPERLINK("http://evil")', tags: ['billing', 'billing:invoice'], errorClass: 'RuntimeException', errorMessage: " \t-2+3 broken", payload: ['secret' => 'payload-value'], handlers: [['name' => 'App\\Handler', 'result' => 'handler-result']]);
        $this->record($at, label: 'other', tags: ['mail']);
        $this->login('exporter');

        $csv = $this->export('csv', ['tag' => 'billing']);
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('text/csv', (string) $this->response('Content-Type'));
        self::assertStringContainsString('attachment; filename=messenger-insight-executions-', (string) $this->response('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $this->response('Cache-Control'));
        self::assertStringStartsWith("\u{feff}execution_id,trace_id,attempt,outcome,", $csv);
        $rows = self::csv($csv);
        self::assertCount(1, $rows, 'the one row of the filter');
        $row = $rows[0];
        self::assertSame(["'=HYPERLINK(\"http://evil\")", 'billing, billing:invoice', 'RuntimeException', "' \t-2+3 broken", 'failed'], [$row['label'], $row['tags'], $row['error_class'], $row['error_message'], $row['outcome']], 'formulas neutralized, also after leading whitespace');
        foreach (['payload-value', 'handler-result', 'App\\Handler'] as $secret) {
            self::assertStringNotContainsString($secret, $csv);
        }
        self::assertArrayNotHasKey('error_details', $row);

        $json = json_decode($this->export('json', ['tag' => 'billing']), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($json) && \is_array($json[0] ?? null));
        self::assertCount(1, $json);
        self::assertSame(['=HYPERLINK("http://evil")', ['billing', 'billing:invoice'], 1, false, " \t-2+3 broken"], [$json[0]['label'], $json[0]['tags'], $json[0]['attempt'], $json[0]['schedule_manual'], $json[0]['error_message']], 'JSON keeps values and types');
        self::assertArrayNotHasKey('payload', $json[0]);

        $xlsx = $this->export('xlsx', ['tag' => 'billing']);
        $sheet = self::sheet($xlsx);
        $cells = html_entity_decode($sheet, \ENT_QUOTES | \ENT_XML1, 'UTF-8'); // the escaping style differs between OpenSpout versions
        self::assertStringContainsString("<t>'=HYPERLINK(\"http://evil\")</t>", $cells);
        self::assertStringContainsString("<t>' \t-2+3 broken</t>", $cells);
        self::assertStringNotContainsString('<f>', $sheet, 'no formula cell');
        self::assertStringNotContainsString('payload-value', $sheet);

        $actions = $this->auditRows();
        self::assertSame(['execution_export', 'execution_export', 'execution_export'], array_column($actions, 'action'), 'one summary entry per export');
        self::assertSame(['success', 'success', 'success'], array_column($actions, 'status'));
        $details = json_decode(self::text($actions[0]['details']), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($details));
        self::assertSame([1, false, false], [$details['rows'] ?? null, $details['limited'] ?? null, $details['delivery_confirmed'] ?? null]);
        self::assertStringNotContainsString('HYPERLINK', self::text($actions[0]['details']), 'no exported row in the audit');
    }

    public function testRightsCsrfAndManipulatedFiltersAreCheckedOnTheServer(): void
    {
        $this->backend();
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'row');
        $this->login('reader');
        $page = $this->get('/admin/messenger-insight/executions/list');
        self::assertSame(0, $page->filter('button[form=mi-export]')->count(), 'no export action without the right');
        $this->post('/admin/messenger-insight/executions/export', ['format' => 'csv', '_token' => 'x']);
        self::assertSame(403, $this->httpStatus());

        $this->login('exporter');
        $this->post('/admin/messenger-insight/executions/export', ['format' => 'csv', '_token' => 'invalid']);
        self::assertSame(403, $this->httpStatus(), 'CSRF');
        $this->browser?->request('GET', '/admin/messenger-insight/executions/export');
        self::assertSame(405, $this->httpStatus(), 'POST only');

        $this->export('csv', ['period' => '30d', 'label' => 'row']);
        self::assertSame(303, $this->httpStatus(), 'an expensive filter over 30 days is refused like in the list');
        self::assertStringContainsString('label=row', (string) $this->response('Location'));
        $this->export('pdf', []);
        self::assertSame(303, $this->httpStatus());
        self::assertSame([], $this->auditRows(), 'refusals write no audit entry');

        // a valid CSRF token never replaces the right: the token of this session, used by users without the export right
        $token = $this->token($this->get('/admin/messenger-insight/executions/list?period=24h'));
        $this->login('reader');
        $this->post('/admin/messenger-insight/executions/export', ['format' => 'csv', '_token' => $token, 'period' => '24h']);
        self::assertSame(403, $this->httpStatus(), 'the execution export right is checked on the server');
        $this->login('auditor');
        $this->post('/admin/messenger-insight/audit/export', ['format' => 'csv', '_token' => $token]);
        self::assertSame(403, $this->httpStatus(), 'the audit export has its own right');
        self::assertSame([], $this->auditRows());
        $this->login('exporter');
        $this->post('/admin/messenger-insight/executions/export', ['format' => 'csv', '_token' => $token, 'period' => '24h']);
        self::assertSame(200, $this->httpStatus(), 'the same token is valid in this session');
    }

    public function testWithoutOpenSpoutTheListOffersNoXlsxAndRefusesIt(): void
    {
        $this->backend([], ['without_xlsx' => true]);
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'row');
        $this->login('exporter');
        $page = $this->get('/admin/messenger-insight/executions/list?period=24h');
        self::assertSame(['csv', 'json'], $page->filter('button[form=mi-export][name=format]')->each(static fn (Crawler $b): string => (string) $b->attr('value')), 'CSV and JSON only');

        $this->export('xlsx', []);
        self::assertSame(303, $this->httpStatus(), 'a manipulated XLSX request is refused');
        self::assertSame([], $this->auditRows(), 'refusals write no audit entry');
        $csv = $this->export('csv', []);
        self::assertSame(200, $this->httpStatus());
        self::assertCount(1, self::csv($csv), 'CSV works without OpenSpout');
    }

    public function testAnEmptyResultAndALimitAreNeverExportedSilently(): void
    {
        $this->backend(['export' => ['csv_limit' => 2]]);
        foreach (['a', 'b', 'c'] as $label) {
            $this->record(new \DateTimeImmutable('-1 hour'), label: $label);
        }
        $this->login('exporter');

        $this->export('csv', ['label' => 'none']);
        self::assertSame(303, $this->httpStatus());
        $list = $this->get((string) $this->response('Location'));
        self::assertStringContainsString('Für diesen Filter gibt es nichts zu exportieren', $list->filter('.alert[role=status]')->text());

        $page = $this->exportPage('csv', []);
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('Export über dem Limit', $page->text());
        self::assertSame([], $this->auditRows(), 'nothing exported, no audit entry');
        $this->browser?->submit($page->filter('button[form=mi-confirm]')->form());
        $limited = $this->download();
        self::assertStringContainsString('-newest-2.csv', (string) $this->response('Content-Disposition'));
        self::assertCount(3, explode("\r\n", trim($limited)), 'header and the two newest rows');
        $details = json_decode(self::text($this->auditRows()[0]['details']), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($details));
        self::assertSame([2, true], [$details['rows'] ?? null, $details['limited'] ?? null]);
    }

    public function testWithoutADurableAuditEntryNothingIsExported(): void
    {
        $this->backend();
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'row');
        $this->login('exporter');
        $this->journalConnection()->executeStatement('DROP TABLE messenger_audit');
        $body = $this->export('csv', []);
        self::assertSame(303, $this->httpStatus());
        self::assertStringNotContainsString('row', $body);
        $list = $this->get((string) $this->response('Location'));
        self::assertStringContainsString('es wurde nichts exportiert', $list->filter('.alert[role=status]')->text());
    }

    public function testTheAuditExportAndTheStatisticsCsv(): void
    {
        $this->backend();
        $writer = $this->service('mi_test.audit_writer');
        \assert($writer instanceof AuditWriter);
        $writer->complete($writer->begin('retry', new ActionContext('@evil', ActionSource::Backend, '=cmd|calc'), 'transport_message', 'failed#1', null, []), 'success', []);
        $this->record(new \DateTimeImmutable('-1 hour'), tags: ['billing', 'billing:invoice'], transport: 'async');
        $this->record(new \DateTimeImmutable('-1 hour'), Outcome::Failed, tags: ['billing', 'mail'], transport: '');
        $this->login('auditexp');
        $page = $this->get('/admin/messenger-insight/audit/list');
        self::assertSame(2, $page->filter('button[form=mi-export]')->count(), 'CSV and JSON');
        $this->browser?->submit($page->filter('button[form=mi-export][value=csv]')->form());
        $csv = $this->download();
        $rows = self::csv($csv);
        $row = $rows[\count($rows) - 1];
        self::assertSame("'@evil", $row['actor_identifier'], 'the actor is protected');
        self::assertStringStartsWith('{', $row['details'], 'the details as one JSON cell: no formula');
        self::assertSame(['request' => ['reason' => '=cmd|calc']], json_decode($row['details'], true), 'the reason of the actor stays in the details');
        $this->browser?->submit($page->filter('button[form=mi-export][value=json]')->form());
        $json = json_decode($this->download(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($json) && \is_array($json[0] ?? null));
        $retry = array_values(array_filter($json, static fn (mixed $e): bool => \is_array($e) && 'retry' === ($e['action'] ?? null)))[0] ?? [];
        self::assertSame(['@evil', ['request' => ['reason' => '=cmd|calc']]], [$retry['actor_identifier'] ?? null, $retry['details'] ?? null], 'JSON unchanged');
        $this->post('/admin/messenger-insight/audit/export', ['format' => 'xlsx', '_token' => $this->token($page)]);
        self::assertSame(303, $this->httpStatus(), 'no XLSX for the audit');

        $this->login('viewer');
        $statistics = $this->get('/admin/messenger-insight/statistics?group=root_tag');
        $link = (string) $statistics->filter('a[href*="statistics/export.csv"]')->attr('href');
        self::assertStringContainsString('group=root_tag', $link);
        $this->get($link);
        $byKey = [];
        foreach (self::csv($this->download()) as $row) {
            $byKey[$row['row_type'].':'.$row['root_tag']] = $row['attempts'];
        }
        self::assertSame(['group:billing' => '2', 'group:mail' => '1', 'total_separately_computed:' => '2'], $byKey, 'overlapping groups and the separate total, never a sum');
        $this->get('/admin/messenger-insight/statistics/export.csv?group=root_tag&period=7d');
        self::assertSame(303, $this->httpStatus(), 'the 24-hour root-tag rule also applies to the export');
        $this->login('none');
        $this->get($link);
        self::assertSame(403, $this->httpStatus());
    }

    public function testAnAuditExportAtExactlyTheLimitKeepsEveryCountedEntry(): void
    {
        $this->backend(['export' => ['csv_limit' => 2]]);
        $writer = $this->service('mi_test.audit_writer');
        \assert($writer instanceof AuditWriter);
        foreach (['retry', 'remove'] as $action) {
            $writer->complete($writer->begin($action, new ActionContext('alice', ActionSource::Backend), 'transport_message', 'x', null, []), 'success', []);
        }
        $this->login('auditexp');
        $page = $this->get('/admin/messenger-insight/audit/list');
        $this->browser?->followRedirects(false);
        $this->browser?->submit($page->filter('button[form=mi-export][value=csv]')->form());
        self::assertSame(200, $this->httpStatus());
        $actions = array_column(self::csv($this->download()), 'action');
        sort($actions);
        self::assertSame(['remove', 'retry'], $actions, 'the counted set: no entry pushed out by the export entry itself');
        self::assertStringNotContainsString('newest', (string) $this->response('Content-Disposition'));
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function export(string $format, array $filter): string
    {
        $this->exportPage($format, $filter);

        return $this->download();
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function exportPage(string $format, array $filter): Crawler
    {
        $token = $this->token($this->get('/admin/messenger-insight/executions/list?period=24h')); // one token per session
        $browser = $this->browser;
        \assert(null !== $browser);
        $browser->followRedirects(false);

        return $browser->request('POST', '/admin/messenger-insight/executions/export', ['format' => $format, '_token' => $token] + $filter + ['period' => '24h']);
    }

    /**
     * The content of the last response, also of a streamed download.
     */
    private function download(): string
    {
        $browser = $this->browser;
        \assert(null !== $browser);

        return $browser->getInternalResponse()->getContent();
    }

    private function token(Crawler $page): string
    {
        $token = $page->filter('#mi-export input[name=_token]');

        return 0 === $token->count() ? 'missing' : (string) $token->attr('value');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function post(string $url, array $parameters): void
    {
        $browser = $this->browser;
        \assert(null !== $browser);
        $browser->request('POST', $url, $parameters);
    }

    private function response(string $header): ?string
    {
        $browser = $this->browser;
        \assert(null !== $browser);

        return $browser->getResponse()->headers->get($header);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditRows(): array
    {
        return array_values($this->journalConnection()->fetchAllAssociative("SELECT action, status, details FROM messenger_audit WHERE action LIKE '%export' ORDER BY id"));
    }

    /**
     * The data rows of a CSV export (UTF-8 BOM, CRLF, RFC 4180) keyed by the header.
     *
     * @return list<array<string, string>>
     */
    private static function csv(string $csv): array
    {
        $lines = array_map(static fn (string $line): array => array_map(static fn (?string $v): string => (string) $v, str_getcsv($line, ',', '"', '')), explode("\r\n", trim(substr($csv, 3))));
        $header = array_shift($lines) ?? [];
        $rows = [];
        foreach ($lines as $line) {
            $rows[] = array_combine($header, $line);
        }

        return $rows;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    private static function sheet(string $xlsx): string
    {
        $file = tempnam(sys_get_temp_dir(), 'mi-xlsx');
        \assert(\is_string($file));
        file_put_contents($file, $xlsx);
        $zip = new \ZipArchive();
        self::assertTrue(true === $zip->open($file), 'a valid XLSX file');
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($file);

        return \is_string($sheet) ? $sheet : '';
    }
}
