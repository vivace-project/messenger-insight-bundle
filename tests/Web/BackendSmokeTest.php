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
 * Every backend page renders in the theme for the collective role.
 *
 * Proves [test-plan/TM-63]
 */
final class BackendSmokeTest extends InsightTestCase
{
    use BackendClient;
    use JournalRows;

    public function testEveryPageRenders(): void
    {
        $this->backend();
        $now = new \DateTimeImmutable();
        $id = $this->record($now->modify('-5 minutes'), Outcome::Failed, errorClass: 'RuntimeException', errorMessage: 'boom', runMs: 12);
        $this->record($now->modify('-3 minutes'), Outcome::Handled, runMs: 5);
        $this->login('admin');
        foreach (['/admin/messenger-insight', '/admin/messenger-insight/executions/list', '/admin/messenger-insight/executions/'.$id.'/detail', '/admin/messenger-insight/transports', '/admin/messenger-insight/transports/async', '/admin/messenger-insight/workers', '/admin/messenger-insight/schedules', '/admin/messenger-insight/statistics', '/admin/messenger-insight/audit/list', '/admin/dashboard'] as $url) {
            $this->get($url);
            self::assertSame(200, $this->httpStatus(), $url."\n".substr(strip_tags($this->body()), 0, 3000));
        }
    }
}
