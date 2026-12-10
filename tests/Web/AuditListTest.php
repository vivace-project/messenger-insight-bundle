<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Web;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Tests\Support\BackendClient;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * The read-only audit list: the default window, exact filters on action, source, status, actor, target type, target,
 * trace and an explicit window; invalid and unknown parameters are rejected visibly and show no rows; an unknown entry
 * is no page.
 *
 * Proves [test-plan/TM-74]
 */
final class AuditListTest extends InsightTestCase
{
    use BackendClient;

    public function testFiltersNarrowTheListAndInvalidOnesAreRejectedVisibly(): void
    {
        $this->backend();
        $writer = $this->service('mi_test.audit_writer');
        \assert($writer instanceof AuditWriter);
        $trace = (string) Uuid::v7();
        $writer->complete($writer->begin('retry', new ActionContext('alice', ActionSource::Backend), 'transport_message', 'failed#1', $trace, []), 'success', []);
        $writer->complete($writer->begin('schedule_pause', new ActionContext('bob', ActionSource::Cli), 'schedule', 'mi_main', null, []), 'failed', []);
        $this->login('admin');
        $rows = fn (string $query): int => $this->get('/admin/messenger-insight/audit/list'.$query)->filter('table tbody tr')->count();

        self::assertSame(2, $rows(''), 'default window: the last 30 days');
        foreach (['?action=retry', '?source=cli', '?status=failed', '?actor=alice', '?target_type=schedule', '?target=failed%231', '?trace='.$trace] as $query) {
            self::assertSame(1, $rows($query), $query);
        }
        self::assertSame(0, $rows('?from=2000-01-01T00:00&until=2000-01-02'), 'an explicit window');

        foreach ([
            'limit=7' => 'Seitengrösse',
            'nope=1' => 'nope',
            'status=done' => 'Status',
            'source=web' => 'Quelle',
            'trace=not-a-uuid' => 'Trace-ID',
            'from=2026-12-02&until=2026-12-01' => 'Bis',
            'until=yesterday' => 'Bis',
            'actor='.str_repeat('a', 256) => 'Benutzer',
        ] as $query => $field) {
            $page = $this->get('/admin/messenger-insight/audit/list?'.$query);
            self::assertSame(200, $this->httpStatus(), $query);
            self::assertStringContainsString('Ungültiger Filter "'.$field.'"', $page->filter('.alert-danger')->text(), $query);
            self::assertSame(0, $page->filter('table tbody tr')->count(), $query.': no rows of an ignored filter');
        }

        $this->get('/admin/messenger-insight/audit/'.Uuid::v7().'/detail');
        self::assertSame(404, $this->httpStatus(), 'unknown entry');
        $this->get('/admin/messenger-insight/audit/not-an-id/detail');
        self::assertSame(404, $this->httpStatus(), 'no route for an invalid id');
    }
}
