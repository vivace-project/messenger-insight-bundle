<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\WithoutScheduler;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;

/**
 * A real installation without symfony/scheduler: the bundle builds without scheduler services, class references or
 * commands, tracking works, the doctor names the package as not installed, and scheduler.enabled: true fails the
 * build. Testsuite "without-scheduler" (not part of
 * the default run): runs in a copy of the package where symfony/scheduler was removed with Composer (gate script).
 *
 * Proves [test-plan/TM-61]
 */
final class WithoutSchedulerTest extends InsightTestCase
{
    protected function setUp(): void
    {
        if (class_exists(\Symfony\Component\Scheduler\Schedule::class) || interface_exists(\Symfony\Component\Scheduler\ScheduleProviderInterface::class)) {
            self::fail('Testsuite "without-scheduler" requires an installation without symfony/scheduler.');
        }
    }

    public function testTheBundleWorksWithoutTheSchedulerPackage(): void
    {
        $this->bootApp();
        foreach (['inspector', 'pause_manager', 'task_trigger', 'history', 'pause_store'] as $name) {
            self::assertFalse($this->container()->has('mi_test.scheduler.'.$name), $name);
        }
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $commands = array_keys($application->all('messenger'));
        self::assertSame([], array_values(array_filter($commands, static fn (string $name): bool => str_starts_with($name, 'messenger:insight:schedule'))), 'no scheduler commands');
        $diagnostics = $this->service('vivace_messenger_insight.integration_diagnostics');
        \assert($diagnostics instanceof IntegrationDiagnostics);
        self::assertSame(['status' => 'not_installed'], $diagnostics->report()['scheduler'] ?? null);
        $this->bus()->dispatch(new AsyncMessage('without-scheduler'));
        $this->consume(['async'], 1);
        self::assertCount(1, $this->executions(), 'tracking works');
        self::assertNull($this->executions()[0]['schedule_run_id']);

        $tester = new \Symfony\Component\Console\Tester\CommandTester($application->find('messenger:insight:doctor'));
        $tester->execute(['--format' => 'json'], ['interactive' => false]);
        $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($report) && \is_array($report['checks'] ?? null));
        /** @var list<array{id: string, status: string, message: string}> $checks */
        $checks = $report['checks'];
        $scheduler = array_column($checks, null, 'id')['scheduler.status'] ?? null;
        self::assertSame(['skip', 'symfony/scheduler is not installed.'], [$scheduler['status'] ?? null, $scheduler['message'] ?? null]);
    }

    public function testExplicitlyEnabledIntegrationFailsWithoutThePackage(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('requires symfony/scheduler');
        $this->bootApp(['insight' => ['scheduler' => ['enabled' => true]]]);
    }
}
