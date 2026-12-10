<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Web;

use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Tests\Support\BackendClient;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * Dashboard, fragments (no-store, role check on every request), the four blocks on the application dashboard, the
 * throughput SVG with links to the matching execution filter, statistics groups (overlapping root tags, synchronous
 * group, skips outside the attempts), schedule cards with jitter and pause state, the Stimulus controller on the
 * theme's application.
 *
 * Proves [test-plan/TM-66, TM-72, TM-73, TM-75]
 */
final class LiveViewTest extends InsightTestCase
{
    use BackendClient;
    use JournalRows;

    public function testFragmentsAreNoStoreAndCheckTheRoleOnEveryRequest(): void
    {
        $this->backend();
        $this->login('viewer');
        foreach (['kpis', 'throughput', 'workers', 'transports', 'failures', 'latest', 'schedules'] as $section) {
            $this->get('/admin/messenger-insight/fragment/'.$section);
            self::assertSame(200, $this->httpStatus(), $section);
            $browser = $this->browser;
            \assert(null !== $browser);
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'), $section);
            self::assertStringNotContainsString('<html', $this->body(), $section.': a fragment, no page');
        }
        $this->get('/admin/messenger-insight/fragment/unknown');
        self::assertSame(404, $this->httpStatus());
        $this->login('lister');
        $this->get('/admin/messenger-insight/fragment/kpis');
        self::assertSame(200, $this->httpStatus());
        $this->login('none');
        $this->get('/admin/messenger-insight/fragment/kpis');
        self::assertSame(403, $this->httpStatus(), 'the session of a user without the right gets no fragment');
    }

    public function testAnEmptyJournalIsExplainedWithoutImplicitZeros(): void
    {
        $this->backend();
        $this->login('viewer');
        $empty = $this->get('/admin/messenger-insight');
        self::assertStringContainsString('In den letzten 7 Tagen wurde keine Execution erfasst', $empty->text());
        self::assertSame(['-', '-', '-'], $empty->filter('.info-box-number')->slice(0, 3)->each(static fn ($n): string => trim($n->text())), 'rates with a denominator of 0 are unknown');
    }

    public function testTheKeyFiguresFollowTheSharedDefinitions(): void
    {
        $this->backend();
        $now = new \DateTimeImmutable('-10 minutes');
        foreach ([Outcome::Handled, Outcome::Handled, Outcome::Failed, Outcome::Retrying, Outcome::Retrying, Outcome::Retrying, Outcome::Retrying] as $outcome) {
            $this->record($now, $outcome, runMs: 10, queueLatencyMs: 20);
        }
        $this->record($now, Outcome::Skipped, runMs: 99_999, skipReason: 'inbox_duplicate');
        $this->login('lister');
        $page = $this->get('/admin/messenger-insight');
        self::assertSame(['2', '1'], $page->filter('.small-box h3')->slice(0, 2)->each(static fn ($n): string => trim($n->text())));
        self::assertSame(['33.3 %', '71.4 %', '57.1 %', '20 ms', '10 ms'], $page->filter('.info-box-number')->each(static fn ($n): string => trim($n->text())), 'H=2, F=1, R=4: 1/3, 5/7, 4/7; skip measurements excluded');
        self::assertStringContainsString('1 Inbox-Skips', $page->text());
        self::assertSame(1, $page->filter('svg[role=img] a[href*="executions/list"]')->count() > 0 ? 1 : 0, 'buckets link to the execution filter with the list right');
        self::assertSame(1, $page->filter('[data-controller="vivace-messenger-insight-refresh"]')->count());
        self::assertSame(1, $page->filter('script[src*="bundles/vivacemessengerinsight/js/messenger-insight.js"]')->count(), 'the controller script after the theme');

        $this->login('viewer');
        $page = $this->get('/admin/messenger-insight');
        self::assertSame(0, $page->filter('svg[role=img] a')->count(), 'no links to a list the user may not open');
        self::assertGreaterThan(0, $page->filter('svg[role=img] rect.text-success')->count(), 'theme colors through the text classes');
        self::assertGreaterThan(0, $page->filter('svg[role=img] title')->count(), 'a tooltip per bucket');
    }

    public function testTheBlocksOnTheApplicationDashboardFollowTheRights(): void
    {
        $this->backend();
        $this->record(new \DateTimeImmutable('-5 minutes'), Outcome::Failed, errorClass: 'RuntimeException', errorMessage: 'block failure');
        $this->login('admin');
        $page = $this->get('/admin/dashboard');
        self::assertSame(200, $this->httpStatus());
        foreach (['Kennzahlen, letzte 24 Stunden', 'Worker', 'Transports', 'Letzte Fehler'] as $title) {
            self::assertStringContainsString($title, $page->filter('.card-title, .small-box p')->text('').' '.$page->text(), $title);
        }
        self::assertStringContainsString('block failure', $page->text());
        $this->login('vivace');
        $page = $this->get('/admin/dashboard');
        self::assertSame(200, $this->httpStatus());
        self::assertStringNotContainsString('block failure', $page->text(), 'a block without the view right renders nothing');
        self::assertSame(0, $page->filter('[data-controller="vivace-messenger-insight-refresh"]')->count());
    }

    public function testStatisticsGroupsAndFilterLinks(): void
    {
        $this->backend();
        $now = new \DateTimeImmutable('-30 minutes');
        $this->record($now, tags: ['billing', 'billing:invoice'], transport: 'async');
        $this->record($now, tags: ['billing', 'mail'], transport: '');
        $this->record($now, Outcome::Skipped, skipReason: 'inbox_duplicate');
        $this->login('lister');
        $page = $this->get('/admin/messenger-insight/statistics?group=root_tag');
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('Root-Tag-Gruppen überlappen', $page->text());
        $rows = $page->filter('#mi-groups tbody tr')->each(static fn ($row): array => [trim($row->filter('td')->eq(0)->filter('[title]')->first()->text()), trim($row->filter('td')->eq(1)->text())]);
        self::assertContains(['billing', '2'], $rows, 'one execution counts once per root');
        self::assertContains(['mail', '1'], $rows);
        self::assertContains(['Ohne Tags', '0'], $rows, 'the skip forms the untagged group without attempts');
        self::assertSame('2', trim($page->filter('#mi-groups tfoot td')->eq(1)->text()), 'separately computed total, no sum of overlapping rows');
        self::assertStringContainsString('tag=billing', (string) $page->filter('#mi-groups tbody a:contains("billing")')->attr('href'));
        $chart = (string) $page->filter('#mi-groups tbody a[href*="/statistics"][href*="tag=billing"]')->attr('href');
        self::assertStringContainsString('group=root_tag', $chart, 'the chart of only this group');
        $this->get($chart);
        self::assertSame(200, $this->httpStatus(), 'the group chart is the statistics page with the filter of the group');
        $long = $this->get('/admin/messenger-insight/statistics?period=7d&group=root_tag');
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('Root-Tag-Gruppen gibt es für Zeiträume bis 24 Stunden', $long->text(), 'a longer window is refused visibly');
        self::assertSame(0, $long->filter('#mi-groups')->count(), 'no root-tag query');
        self::assertStringContainsString('Abschluss-Fehlerquote', $long->text(), 'the key figures stay');
        $sorted = $this->get('/admin/messenger-insight/statistics?period=24h&group=root_tag&sort=failed');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(3, $sorted->filter('#mi-groups tbody tr'), 'sorting reorders the loaded groups only');
        $this->get('/admin/messenger-insight/statistics?period=7d&sort=unknown');
        self::assertStringContainsString('Sortierung', $this->body(), 'an unknown sort order is refused visibly');

        $page = $this->get('/admin/messenger-insight/statistics?group=transport');
        self::assertStringContainsString('synchron (ohne Transport)', $page->text());
        $sync = (string) $page->filter('#mi-groups tbody a:contains("synchron")')->attr('href');
        self::assertStringContainsString('transport%5B0%5D=-', $sync, 'the synchronous group links to "without transport"');
        self::assertCount(1, $this->get($sync)->filter('form[action$="batch-delete"] tbody tr, .card tbody tr')->reduce(static fn ($row): bool => $row->filter('td')->count() > 3), 'and the link finds the synchronous execution (transport NULL)');
        $page = $this->get('/admin/messenger-insight/statistics?period=nope');
        self::assertStringContainsString('Ungültiger Filter', $page->filter('.alert-danger')->text());
        $this->login('viewer');
        $page = $this->get('/admin/messenger-insight/statistics?group=class');
        self::assertSame(0, $page->filter('#mi-groups tbody a[href*="/executions/list"]')->count(), 'no list links without the list right');
    }

    public function testScheduleCardsShowJitterPausesAndRuns(): void
    {
        $this->backend();
        $this->login('viewer');
        $page = $this->get('/admin/messenger-insight/schedules');
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('mi_main', $page->text());
        self::assertStringContainsString('with 0-30 second jitter', $page->text(), 'the jitter in the native trigger text, not repeated');
        self::assertStringContainsString('report.daily', $page->text());
        self::assertStringContainsString('manueller Trigger versendet die Task-Message einmal', $page->text());
        $page = $this->get('/admin/messenger-insight/workers');
        self::assertStringContainsString('Kein Worker beobachtet', $page->text());
        $page = $this->get('/admin/messenger-insight/transports');
        self::assertStringContainsString('Synchron und Scheduler', $page->text(), 'scheduler transports are listed');
        self::assertStringContainsString('nicht anwendbar', $page->text(), 'their count is "not applicable", never 0');
    }

    public function testTheTriggerIsOfferedOnlyWithItsCapability(): void
    {
        $this->backend();
        $this->login('admin');
        self::assertGreaterThan(0, $this->get('/admin/messenger-insight/schedules')->filter('input[name=operation][value=trigger]')->count(), 'offered with the capability');
        $this->backend(['scheduler' => ['trigger' => ['enabled' => false]]]);
        $this->login('admin');
        $page = $this->get('/admin/messenger-insight/schedules');
        self::assertSame(200, $this->httpStatus());
        self::assertSame(0, $page->filter('input[name=operation][value=trigger]')->count(), 'no action that can only be refused');
        self::assertStringContainsString('Manueller Trigger nicht verfügbar: Manuelle Trigger sind deaktiviert.', $page->text(), 'the reason once');
        self::assertGreaterThan(0, $page->filter('input[name=operation][value=pause]')->count(), 'pause stays');
    }
}
