<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\WithoutAdmin;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Export\JournalExport;
use Vivace\MessengerInsightBundle\Export\StatisticsExport;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\ExecutionListItem;
use Vivace\MessengerInsightBundle\Read\ExecutionRepository;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * A real installation without the optional backend (no Vivace admin, theme, block bundle and exporter): the bundle
 * records and reads the journal, the doctor skips the backend without a failed package check, and neither a backend
 * nor an export service exists. Testsuite "without-admin" (not part of the default run): runs after the packages of
 * the backend were removed with Composer.
 */
final class WithoutAdminTest extends InsightTestCase
{
    use JournalRows;

    protected function setUp(): void
    {
        if (class_exists(\Vivace\AdminBundle\VivaceAdminBundle::class) || interface_exists(\Vivace\Exporter\Writer\TypedWriterInterface::class)) {
            self::fail('Testsuite "without-admin" requires an installation without the Vivace admin and vivace-project/exporter.');
        }
    }

    public function testTheDoctorSkipsTheBackendWithoutAFailedPackageCheck(): void
    {
        $kernel = $this->bootApp();
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:insight:doctor'));
        $tester->execute(['--format' => 'json'], ['interactive' => false]);
        $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($report) && \is_array($report['checks'] ?? null));
        /** @var list<array{id: string, status: string, message: string, details: array<string, mixed>}> $list */
        $list = $report['checks'];
        $checks = array_column($list, null, 'id');
        self::assertSame('pass', $checks['platform.packages']['status'] ?? null, 'the packages of the backend are optional');
        self::assertSame('skip', $checks['platform.backend']['status'] ?? null);
        self::assertSame('pass', $checks['operations.exports']['status'] ?? null);
        self::assertSame('not_installed', $checks['operations.exports']['details']['xlsx'] ?? null);
    }

    public function testTheJournalWorksWithoutBackendAndExportServices(): void
    {
        $kernel = $this->bootApp();
        $this->record(new \DateTimeImmutable('-1 hour'), Outcome::Handled, label: 'row');
        $executions = $this->service('mi_test.api.'.ExecutionRepository::class);
        \assert($executions instanceof ExecutionRepository);
        $filter = ExecutionFilter::fromQuery(['period' => '24h'], new \DateTimeImmutable(), new \DateTimeZone('UTC'));
        self::assertSame(['row'], array_map(static fn (ExecutionListItem $item): ?string => $item->label, $executions->list($filter)->items));

        $container = $kernel->getContainer();
        self::assertFalse($container->has('mi_test.api.'.JournalExport::class));
        self::assertFalse($container->has('mi_test.api.'.StatisticsExport::class));
        self::assertFalse($container->getParameter('vivace_messenger_insight.backend.active'));
        self::assertSame('missing_bundles', $container->getParameter('vivace_messenger_insight.backend.status'));
    }
}
