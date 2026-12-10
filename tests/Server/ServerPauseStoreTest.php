<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Server;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\Group;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\PauseStore;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * Pause store on a real server database outage: the journal session is killed by the server (KILL), an unreachable
 * server for a process without a known state. The last known state applies including its expiry, the initial
 * strategy decides without one, and a pause change during the outage is never reported as successful.
 * Testsuite "server" (not part of the default run); requires MI_TEST_DATABASE_URL (see CONTRIBUTING.md).
 *
 * Proves [test-plan/TM-54]
 */
#[Group('scheduler')]
final class ServerPauseStoreTest extends InsightTestCase
{
    protected function setUp(): void
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        if (!\is_string($url) || !str_starts_with($url, 'mysql')) {
            self::fail('Testsuite "server" requires MI_TEST_DATABASE_URL=mysql://... or mysqli://... (see CONTRIBUTING.md).');
        }
    }

    public function testLastKnownStateInitialStrategyAndNoSilentSuccessOnAServerOutage(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['pause' => ['cache_ttl' => 0]]]]);
        $manager = $this->service('mi_test.scheduler.pause_manager');
        $store = $this->service('mi_test.scheduler.pause_store');
        \assert($manager instanceof PauseManager && $store instanceof PauseStore);
        self::assertSame(ActionStatus::Success, $manager->pause('mi_run', 'direct', new ActionContext('admin', ActionSource::Backend))->status);
        self::assertSame([true, 'fresh'], [$store->decide('mi_run', 'direct')->paused, $store->decide('mi_run', 'direct')->source]);

        // the server ends the journal session
        $this->killJournalSession();
        $known = $store->decide('mi_run', 'direct');
        self::assertSame([true, 'last_known'], [$known->paused, $known->source], 'the last known state applies');

        $this->killJournalSession();
        $change = $manager->pause('mi_run', 'relay', new ActionContext('admin', ActionSource::Backend));
        self::assertNotSame(ActionStatus::Success, $change->status, 'no pause change reported as successful during the outage');
        self::assertContains($change->reason, ['audit_unavailable', 'pause_store_unavailable', 'persistence_unconfirmed']);
        $recovered = $store->decide('mi_run', 'direct');
        self::assertSame('fresh', $recovered->source, 'loaded freshly after the recovery');
        self::assertNull($store->find('mi_run', 'relay'), 'the refused change left no pause');

        // a process without a known state and an unreachable server
        $url = (string) getenv('MI_TEST_DATABASE_URL');
        $params = (new DsnParser(['mysql' => 'pdo_mysql', 'mysqli' => 'mysqli']))->parse($url);
        $unreachable = DriverManager::getConnection(['host' => '127.0.0.1', 'port' => 1] + $params);
        $open = (new PauseStore($unreachable, 0, false))->decide('mi_run', 'direct');
        $closed = (new PauseStore($unreachable, 0, true))->decide('mi_run', 'direct');
        self::assertSame([false, 'initial_unknown'], [$open->paused, $open->source], 'initially unknown: fail-open by default');
        self::assertSame([true, 'initial_unknown'], [$closed->paused, $closed->source], 'optional fail-closed');
        fwrite(\STDERR, \sprintf("\n[measurement] pause store outage: killed session -> %s, change during outage -> %s/%s, unreachable server -> %s/%s\n", $known->source, $change->status->value, $change->reason, $open->source, $closed->paused ? 'deny' : 'allow'));
    }

    private function killJournalSession(): void
    {
        $journal = $this->journalConnection();
        $id = $journal->fetchOne('SELECT CONNECTION_ID()');
        $this->other()->executeStatement('KILL '.(is_numeric($id) ? (int) $id : 0));
    }

    private function other(): Connection
    {
        $url = getenv('MI_TEST_DATABASE_URL');
        \assert(\is_string($url));

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql', 'mysqli' => 'mysqli']))->parse($url));
    }
}
