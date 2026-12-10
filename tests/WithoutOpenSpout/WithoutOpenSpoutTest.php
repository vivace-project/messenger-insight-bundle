<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\WithoutOpenSpout;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Export\ExportFormat;
use Vivace\MessengerInsightBundle\Export\ExportRefused;
use Vivace\MessengerInsightBundle\Export\JournalExport;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * A real installation without the optional openspout/openspout package: the Doctor names XLSX as not offered without a
 * failed package check, the execution export offers CSV and JSON only and refuses XLSX, CSV and JSON exports work.
 * Testsuite "without-openspout" (not part of the default run): runs in a copy of the package where openspout/openspout
 * was removed with Composer (gate script).
 *
 * Proves [test-plan/TM-77]
 */
final class WithoutOpenSpoutTest extends InsightTestCase
{
    use JournalRows;

    protected function setUp(): void
    {
        if (class_exists(\OpenSpout\Writer\XLSX\Writer::class)) {
            self::fail('Testsuite "without-openspout" requires an installation without openspout/openspout.');
        }
    }

    public function testTheDoctorNamesXlsxAsNotOfferedWithoutAFailedPackageCheck(): void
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
        self::assertSame('pass', $checks['platform.packages']['status'] ?? null, 'openspout/openspout is optional');
        self::assertSame('pass', $checks['operations.exports']['status'] ?? null);
        self::assertSame('not_installed', $checks['operations.exports']['details']['xlsx'] ?? null);
        self::assertStringContainsString('openspout/openspout', $checks['operations.exports']['message'] ?? '');
    }

    public function testTheExecutionExportOffersCsvAndJsonOnly(): void
    {
        $this->bootApp();
        $this->record(new \DateTimeImmutable('-1 hour'), Outcome::Handled, label: 'row');
        $exports = $this->service('mi_test.api.'.JournalExport::class);
        \assert($exports instanceof JournalExport);
        self::assertSame(['csv', 'json'], array_keys($exports->executionFormats()));
        $context = new ActionContext('cli:test', ActionSource::Cli);
        $filter = ExecutionFilter::fromQuery(['period' => '24h'], new \DateTimeImmutable(), new \DateTimeZone('UTC'));
        try {
            $exports->startExecutions($filter, ExportFormat::Xlsx, $context);
            self::fail('XLSX must be refused');
        } catch (ExportRefused $e) {
            self::assertSame('format_not_supported', $e->reason);
        }
        foreach ([ExportFormat::Csv, ExportFormat::Json] as $format) {
            $target = $this->stateDir().'/export.'.$format->value;
            $result = $exports->startExecutions($filter, $format, $context)->writeTo($target);
            self::assertSame([1, 'success'], [$result->rows, $result->status->value], $format->value);
            self::assertStringContainsString('row', (string) file_get_contents($target));
        }
    }
}
