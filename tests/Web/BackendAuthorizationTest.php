<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Web;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\BackendClient;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;

/**
 * Server-side authorization of every backend route, fragment and action; the payload right on every read path;
 * changing actions only as POST with a CSRF token and a confirmation step; the audit admin read-only; a disabled
 * backend without routes; an unreadable journal shown as such.
 *
 * Proves [test-plan/TM-63, TM-69, TM-74, TM-110]
 */
final class BackendAuthorizationTest extends InsightTestCase
{
    use BackendClient;
    use JournalRows;

    private const string SECRET = 'payload-secret-4711';

    protected function tearDown(): void
    {
        AuditFaultConnection::reset();
        parent::tearDown();
    }

    public function testUsersWithoutRightsGetNoPageFragmentOrDetail(): void
    {
        $this->backend();
        $id = $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed, errorClass: 'RuntimeException');
        $this->get('/admin/messenger-insight');
        self::assertSame(401, $this->httpStatus(), 'anonymous: the firewall asks for authentication');
        $this->login('none');
        foreach ($this->routes($id) as $url) {
            $this->get($url);
            self::assertSame(403, $this->httpStatus(), $url);
        }
        $this->login('viewer');
        foreach (['/admin/messenger-insight/executions/list', '/admin/messenger-insight/executions/'.$id.'/detail', '/admin/messenger-insight/executions/'.$id.'/failures', '/admin/messenger-insight/executions/'.$id.'/delete', '/admin/messenger-insight/audit/list'] as $url) {
            $this->get($url);
            self::assertSame(403, $this->httpStatus(), 'view right only: '.$url);
        }
        $this->login('auditor');
        $this->get('/admin/messenger-insight');
        self::assertSame(403, $this->httpStatus(), 'the audit right is no view right');
        $this->get('/admin/messenger-insight/audit/list');
        self::assertSame(200, $this->httpStatus());
    }

    public function testTheMenuShowsOnlyGrantedEntriesAndViewersGetNoDetailLinks(): void
    {
        $this->backend();
        $id = $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed, errorClass: 'RuntimeException', errorMessage: 'boom');
        $this->login('viewer');
        $page = $this->get('/admin/messenger-insight');
        self::assertSame(200, $this->httpStatus());
        $menu = $page->filter('.app-sidebar')->text();
        self::assertStringContainsString('Statistik', $menu);
        self::assertStringNotContainsString('Executions', $menu, 'no entry without the list right');
        self::assertStringNotContainsString('Audit', $menu);
        self::assertStringNotContainsString('/executions/'.$id.'/detail', $this->body(), 'no detail link without the view right');
        self::assertStringContainsString('boom', $this->body(), 'the dashboard shows the latest failures with the view right');

        $this->login('admin');
        $menu = $this->get('/admin/messenger-insight')->filter('.app-sidebar')->text();
        foreach (['Dashboard', 'Executions', 'Transports', 'Worker', 'Schedules', 'Statistik', 'Audit'] as $entry) {
            self::assertStringContainsString($entry, $menu, 'collective role: '.$entry);
        }
        self::assertStringContainsString('/executions/'.$id.'/detail', $this->body());
    }

    public function testMissingOptionalIntegrationsHaveNoEntryNoPageAndNoArea(): void
    {
        $this->backend(['workers' => ['enabled' => false], 'transports' => ['enabled' => false], 'scheduler' => ['enabled' => false]]);
        $this->login('admin');
        $page = $this->get('/admin/messenger-insight');
        self::assertSame(200, $this->httpStatus(), 'the dashboard works without the optional integrations');
        $menu = $page->filter('.app-sidebar')->text();
        foreach (['Transports', 'Worker', 'Schedules'] as $entry) {
            self::assertStringNotContainsString($entry, $menu, 'no entry for a missing integration: '.$entry);
        }
        foreach (['Dashboard', 'Executions', 'Statistik', 'Audit'] as $entry) {
            self::assertStringContainsString($entry, $menu, $entry);
        }
        self::assertSame(0, $page->filter('[data-url$="/fragment/workers"], [data-url$="/fragment/transports"]')->count(), 'no live area of a missing integration');
        foreach (['/admin/messenger-insight/workers', '/admin/messenger-insight/transports', '/admin/messenger-insight/schedules', '/admin/messenger-insight/fragment/workers', '/admin/messenger-insight/fragment/transports', '/admin/messenger-insight/fragment/schedules'] as $url) {
            $this->get($url);
            self::assertSame(404, $this->httpStatus(), $url);
        }
        $blocks = $this->get('/admin/dashboard');
        self::assertSame(200, $this->httpStatus(), 'the blocks render without the optional integrations');
        self::assertSame(0, $blocks->filter('[data-url$="/fragment/workers"], [data-url$="/fragment/transports"]')->count(), 'no block of a missing integration');
        self::assertSame(1, $blocks->filter('[data-url$="/fragment/kpis"]')->count(), 'the other blocks stay');
    }

    public function testThePayloadNeedsThePayloadRightOnEveryPath(): void
    {
        $this->backend(); // the journal row carries a stored payload (recorder)
        $id = $this->record(new \DateTimeImmutable('-1 minute'), payload: ['token' => self::SECRET]);
        foreach (['reader' => false, 'payload' => true, 'admin' => true] as $user => $allowed) {
            $this->login($user);
            $this->get('/admin/messenger-insight/executions/'.$id.'/detail');
            self::assertSame(200, $this->httpStatus());
            self::assertSame($allowed, str_contains($this->body(), self::SECRET), $user.': detail');
            foreach (['/admin/messenger-insight/executions/list', '/admin/messenger-insight', '/admin/messenger-insight/fragment/latest', '/admin/messenger-insight/statistics'] as $url) {
                $this->get($url);
                self::assertStringNotContainsString(self::SECRET, $this->body(), $user.': no payload in '.$url);
            }
        }
        $this->login('reader');
        $this->get('/admin/messenger-insight/executions/'.$id.'/detail');
        self::assertStringContainsString('Payload-Recht', $this->body(), 'the hidden payload is explained');
    }

    public function testTheLivePayloadNeedsTheRightAndTheGlobalRelease(): void
    {
        $this->backend(['transports' => ['allow_payload_view' => false]]);
        $id = $this->failedMessage();
        $this->login('admin');
        $this->get('/admin/messenger-insight/transports/failed/messages/'.$id);
        self::assertSame(200, $this->httpStatus());
        self::assertStringNotContainsString(self::SECRET, $this->body(), 'a role never re-enables the globally disabled live payload');

        $this->backend();
        $id = $this->failedMessage();
        foreach (['viewer' => false, 'admin' => true] as $user => $allowed) {
            $this->login($user);
            $this->get('/admin/messenger-insight/transports/failed/messages/'.$id);
            self::assertSame(200, $this->httpStatus());
            self::assertSame($allowed, str_contains($this->body(), self::SECRET), $user);
        }
    }

    public function testExecutionDeletionIsPostWithCsrfConfirmationAndAuditFirst(): void
    {
        $this->backend();
        $id = $this->record(new \DateTimeImmutable('-2 minutes'), Outcome::Failed);
        $other = $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed);
        $browser = $this->browser;
        \assert(null !== $browser);
        $this->login('reader');
        $browser->request('POST', '/admin/messenger-insight/executions/'.$id.'/delete', ['_token' => 'x']);
        self::assertSame(403, $this->httpStatus(), 'the role is checked first');
        $this->login('deleter');
        $page = $this->get('/admin/messenger-insight/executions/'.$id.'/delete');
        self::assertSame(200, $this->httpStatus(), 'GET only shows the confirmation');
        self::assertSame(2, $this->executionCount());
        // a valid token of this session never replaces the role
        $this->login('reader');
        $browser->request('POST', '/admin/messenger-insight/executions/'.$id.'/delete', ['_token' => (string) $page->filter('#mi-confirm input[name=_token]')->attr('value')]);
        self::assertSame(403, $this->httpStatus(), 'the role is checked on the server');
        self::assertSame(2, $this->executionCount());
        $this->login('deleter');
        $browser->request('POST', '/admin/messenger-insight/executions/'.$id.'/delete', ['_token' => 'invalid']);
        self::assertSame(403, $this->httpStatus(), 'invalid CSRF token');
        self::assertSame(2, $this->executionCount());
        $browser->request('GET', '/admin/messenger-insight/executions/batch-delete');
        self::assertSame(405, $this->httpStatus(), 'no change over GET');

        $browser->submit($page->filter('button[form=mi-confirm]')->form());
        self::assertSame(303, $this->httpStatus());
        self::assertSame(1, $this->executionCount());
        $list = $browser->followRedirect();
        self::assertStringContainsString('Gelöscht.', $list->filter('.alert[role=status]')->text(), 'the result on the page of the action');

        // batch: the first POST only confirms
        $form = $list->filter('form[action$="batch-delete"]')->form();
        $box = $form->get('ids[0]');
        \assert($box instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField);
        $box->tick();
        $confirm = $browser->submit($form);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(1, $this->executionCount(), 'nothing deleted before the confirmation');
        $browser->submit($confirm->filter('button[form=mi-confirm]')->form());
        self::assertSame(303, $this->httpStatus());
        self::assertSame(0, $this->executionCount());
        self::assertSame(['execution_delete', 'batch_execution_delete'], array_column($this->journalConnection()->fetchAllAssociative('SELECT action FROM messenger_audit ORDER BY id'), 'action'));
        self::assertNotSame($id, $other);
    }

    public function testNoDeletionWhenTheAuditIsUnavailable(): void
    {
        $this->backend([], self::faultJournal());
        $id = $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed);
        $browser = $this->browser;
        \assert(null !== $browser);
        $this->login('deleter');
        $page = $this->get('/admin/messenger-insight/executions/'.$id.'/delete');
        AuditFaultConnection::$failInsert = true;
        $browser->submit($page->filter('button[form=mi-confirm]')->form());
        $list = $browser->followRedirect();
        self::assertSame(1, $this->executionCount(), 'audit-first: no change');
        self::assertStringContainsString('Das Audit ist nicht verfügbar', $list->filter('.alert[role=status]')->text());
        self::assertStringContainsString('kein Audit-Eintrag', $list->filter('.alert[role=status]')->text());
    }

    public function testTransportActionsNeedTheRoleTheCapabilityTheTokenAndTheConfirmation(): void
    {
        $this->backend(['workers' => ['enabled' => false]], ['messenger' => ['routing' => [ActionMessage::class => 'async']]]);
        $id = $this->failedMessage();
        $browser = $this->browser;
        \assert(null !== $browser);
        $this->login('viewer');
        $page = $this->get('/admin/messenger-insight/transports/failed');
        self::assertSame(0, $page->filter('button[value=retry]')->count(), 'no action without the right');
        $browser->request('POST', '/admin/messenger-insight/transports/failed/action', ['operation' => 'retry', 'ids' => [$id], '_token' => 'x']);
        self::assertSame(403, $this->httpStatus());

        $this->login('operator');
        $page = $this->get('/admin/messenger-insight/transports/failed');
        self::assertSame(1, $page->filter('button[value=retry]')->count());
        $browser->request('POST', '/admin/messenger-insight/transports/failed/action', ['operation' => 'remove', 'ids' => [$id], '_token' => 'invalid']);
        self::assertSame(403, $this->httpStatus(), 'invalid CSRF token');
        $form = $page->filter('button[value=retry]')->form();
        // a valid token of this session never replaces the right
        $this->login('viewer');
        $browser->request('POST', '/admin/messenger-insight/transports/failed/action', ['operation' => 'retry', 'ids' => [$id], '_token' => (string) $page->filter('form[action$="/transports/failed/action"] input[name=_token]')->first()->attr('value'), 'confirmed' => '1']);
        self::assertSame(403, $this->httpStatus(), 'the right is checked on the server');
        self::assertSame(1, $this->queued('failed'));
        $this->login('operator');
        $box = $form->get('ids[0]');
        \assert($box instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField);
        $box->tick();
        $confirm = $browser->submit($form);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(1, $this->queued('failed'), 'the first POST changes nothing');
        $browser->submit($confirm->filter('button[form=mi-confirm]')->form());
        self::assertSame(303, $this->httpStatus());
        $result = $browser->followRedirect();
        self::assertSame(0, $this->queued('failed'));
        self::assertSame(1, $this->queued('async'));
        self::assertStringContainsString('Erneut versendet.', $result->filter('.alert[role=status]')->text());
        $audit = $this->journalConnection()->fetchAssociative('SELECT action, actor_identifier, source FROM messenger_audit');
        self::assertSame(['action' => 'retry', 'actor_identifier' => 'operator', 'source' => 'backend'], $audit, 'the actor from the authenticated user');
        // the async transport is no failure transport: retry is not offered and refused by the service
        $page = $this->get('/admin/messenger-insight/transports/async');
        self::assertSame(0, $page->filter('button[value=retry]')->count(), 'a disabled capability is not offered to an operator');
        $this->login('admin');
        $entry = $this->get((string) $this->get('/admin/messenger-insight/audit/list')->filter('table tbody a')->first()->attr('href'));
        self::assertStringEndsWith('/transports/failed', (string) $entry->filter('a:contains("Transport anzeigen")')->attr('href'), 'the audit entry links its transport');
    }

    public function testScheduleActionsNeedTheirRolesTokenAndConfirmation(): void
    {
        $this->backend();
        $browser = $this->browser;
        \assert(null !== $browser);
        $this->login('viewer');
        $page = $this->get('/admin/messenger-insight/schedules');
        self::assertSame(200, $this->httpStatus());
        self::assertSame(0, $page->filter('form[action$="/schedules/action"]')->count(), 'no action without a right');
        $browser->request('POST', '/admin/messenger-insight/schedules/action', ['operation' => 'pause', 'schedule' => 'mi_main', '_token' => 'x']);
        self::assertSame(403, $this->httpStatus());

        $this->login('operator');
        $page = $this->get('/admin/messenger-insight/schedules');
        $pause = $page->filter('form[action$="/schedules/action"] input[name=operation][value=pause]')->first()->ancestors()->filter('form')->first()->form();
        // a valid token of this session never replaces the right
        $this->login('viewer');
        $browser->request('POST', '/admin/messenger-insight/schedules/action', ['operation' => 'pause', 'schedule' => 'mi_main', '_token' => (string) $page->filter('form[action$="/schedules/action"] input[name=_token]')->first()->attr('value'), 'confirmed' => '1']);
        self::assertSame(403, $this->httpStatus(), 'the right is checked on the server');
        self::assertSame(0, $this->pauses());
        $this->login('operator');
        $confirm = $browser->submit($pause);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(0, $this->pauses(), 'the first POST changes nothing');
        $form = $confirm->filter('button[form=mi-confirm]')->form();
        $form['reason'] = 'Wartung';
        $browser->submit($form);
        self::assertSame(303, $this->httpStatus());
        $result = $browser->followRedirect();
        self::assertSame(1, $this->pauses());
        self::assertStringContainsString('Pausiert.', $result->filter('.alert[role=status]')->text());
        self::assertStringContainsString('pausiert', $result->filter('[data-mi-content]')->text());
        $browser->request('POST', '/admin/messenger-insight/schedules/action', ['operation' => 'resume', 'schedule' => 'mi_main', '_token' => 'invalid', 'confirmed' => '1']);
        self::assertSame(403, $this->httpStatus());
        self::assertSame(1, $this->pauses());
    }

    public function testTheAuditAdminIsReadOnly(): void
    {
        $this->backend();
        $router = $this->service('router');
        \assert($router instanceof RouterInterface);
        $names = array_values(array_filter(array_keys($router->getRouteCollection()->all()), static fn (string $name): bool => str_starts_with($name, 'vivace_messenger_insight_audit')));
        sort($names);
        self::assertSame(['vivace_messenger_insight_audit_detail', 'vivace_messenger_insight_audit_export', 'vivace_messenger_insight_audit_list'], $names, 'no create, edit, delete or batch route; the audited export (POST) since stage 6');
        $executions = array_values(array_filter(array_keys($router->getRouteCollection()->all()), static fn (string $name): bool => str_starts_with($name, 'vivace_messenger_insight_execution')));
        sort($executions);
        self::assertSame(['vivace_messenger_insight_execution_batch_remove', 'vivace_messenger_insight_execution_detail', 'vivace_messenger_insight_execution_export', 'vivace_messenger_insight_execution_failures', 'vivace_messenger_insight_execution_list', 'vivace_messenger_insight_execution_remove'], $executions, 'no edit or create route on the journal; the audited export (POST) since stage 6');
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            // the audited exports are POST; the statistics CSV (aggregates, no audit) is a GET download
            if (str_ends_with($name, '_action') || str_ends_with($name, '_batch_remove') || \in_array($name, ['vivace_messenger_insight_execution_export', 'vivace_messenger_insight_audit_export'], true)) {
                self::assertSame(['POST'], $route->getMethods(), $name);
            }
        }
    }

    public function testADisabledBackendHasNoRoutesAndNoServices(): void
    {
        foreach ([['admin' => ['enabled' => false]], ['enabled' => false]] as $insight) {
            $this->backend($insight);
            $this->login('admin');
            $this->get('/admin/messenger-insight');
            self::assertSame(404, $this->httpStatus(), json_encode($insight, \JSON_THROW_ON_ERROR));
            $this->get('/admin/messenger-insight/executions/list');
            self::assertSame(404, $this->httpStatus());
            self::assertFalse($this->container()->has('vivace_messenger_insight.backend.controller.pages'));
        }
    }

    public function testAnUnreadableJournalIsShownAsSuch(): void
    {
        $this->backend([], self::faultJournal());
        $id = $this->record(new \DateTimeImmutable('-1 minute'), Outcome::Failed);
        $this->login('admin');
        AuditFaultConnection::$failExecutions = true;
        foreach (['/admin/messenger-insight/executions/list', '/admin/messenger-insight/executions/'.$id.'/detail'] as $url) {
            $this->get($url);
            self::assertSame(503, $this->httpStatus(), $url);
            self::assertStringContainsString('Das Journal kann im Moment nicht gelesen werden', $this->body());
        }
        $this->get('/admin/messenger-insight');
        self::assertSame(200, $this->httpStatus(), 'the dashboard stays usable');
        self::assertStringContainsString('Nicht verfügbar', $this->body(), 'unavailable, no implicit zero');
    }

    /**
     * @return list<string>
     */
    private function routes(string $id): array
    {
        $routes = ['/admin/messenger-insight', '/admin/messenger-insight/transports', '/admin/messenger-insight/transports/failed', '/admin/messenger-insight/workers', '/admin/messenger-insight/schedules', '/admin/messenger-insight/statistics', '/admin/messenger-insight/executions/list', '/admin/messenger-insight/executions/'.$id.'/detail', '/admin/messenger-insight/executions/'.$id.'/failures', '/admin/messenger-insight/executions/'.$id.'/delete', '/admin/messenger-insight/audit/list', '/admin/messenger-insight/audit/'.Uuid::v7()->toRfc4122().'/detail'];
        foreach (['kpis', 'throughput', 'workers', 'transports', 'failures', 'latest', 'schedules'] as $section) {
            $routes[] = '/admin/messenger-insight/fragment/'.$section;
        }

        return $routes;
    }

    private function failedMessage(): string
    {
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->send(new Envelope(new ActionMessage(self::SECRET), [
            new BusNameStamp('messenger.bus.default'),
            new TraceStamp(Uuid::v7()->toRfc4122(), (int) floor(microtime(true) * 1000)),
            ErrorDetailsStamp::create(new \DomainException('boom')),
            new SentToFailureTransportStamp('async'),
        ]));
        $id = $this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'");
        \assert(is_numeric($id));

        return (string) $id;
    }

    private function queued(string $queue): int
    {
        $count = $this->businessConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);

        return is_numeric($count) ? (int) $count : -1;
    }

    private function executionCount(): int
    {
        $count = $this->journalConnection()->fetchOne('SELECT COUNT(*) FROM messenger_execution');

        return is_numeric($count) ? (int) $count : -1;
    }

    private function pauses(): int
    {
        $count = $this->journalConnection()->fetchOne('SELECT COUNT(*) FROM messenger_schedule_pause');

        return is_numeric($count) ? (int) $count : -1;
    }
}
