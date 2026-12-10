<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Export\ExportFormat;
use Vivace\MessengerInsightBundle\Export\ExportRefused;
use Vivace\MessengerInsightBundle\Export\FormulaGuard;
use Vivace\MessengerInsightBundle\Export\JournalExport;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;
use Vivace\MessengerInsightBundle\Tests\Support\ShortWriteStream;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;

/**
 * Export runs outside the backend: a read failure during the stream leaves a visibly incomplete file (CSV marker row,
 * unterminated JSON, no XLSX) and a failed audit completion, never a complete-looking file; temporary XLSX files are
 * removed after an error and after a client abort; a workbook copied only partly to its target is a failed export;
 * formula protection also for invalid UTF-8.
 *
 * Proves [test-plan/TM-77]
 */
final class ExportRunTest extends InsightTestCase
{
    use JournalRows;

    protected function tearDown(): void
    {
        AuditFaultConnection::reset();
        parent::tearDown();
    }

    public function testAReadFailureDuringTheStreamLeavesAVisiblyIncompleteFile(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]] + self::faultJournal());
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'row');
        $temporary = $this->temporaryDirectories();
        foreach (ExportFormat::cases() as $format) {
            AuditFaultConnection::reset();
            $run = $this->exports()->startExecutions($this->filter(), $format, new ActionContext('cli:test', ActionSource::Cli));
            AuditFaultConnection::$failQueryPattern = '/^SELECT id, execution_id, trace_id, attempt, outcome/';
            $target = $this->target($format);
            $result = $run->writeTo($target);
            $content = is_file($target) ? (string) file_get_contents($target) : '';
            @unlink($target);

            self::assertSame([ActionStatus::Failed, 'export_failed', 0, 'failed'], [$result->status, $result->reason, $result->rows, $result->auditStatus], $format->value);
            match ($format) {
                ExportFormat::Csv => self::assertStringContainsString('#export_incomplete', $content, 'a marker row instead of a complete-looking file'),
                ExportFormat::Json => self::assertNull(json_decode($content), 'unterminated JSON'),
                ExportFormat::Xlsx => self::assertSame('', $content, 'no workbook'),
            };
        }
        self::assertSame($temporary, $this->temporaryDirectories(), 'no temporary XLSX directory remains');
    }

    public function testAClientAbortEndsTheStreamAndRemovesTheTemporaryFiles(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        for ($i = 0; $i < 501; ++$i) {
            $this->record(new \DateTimeImmutable('-1 hour'), label: 'row'.$i, trace: Uuid::v7());
        }
        $temporary = $this->temporaryDirectories();
        $run = $this->exports()->startExecutions($this->filter(), ExportFormat::Xlsx, new ActionContext('cli:test', ActionSource::Cli));
        $target = $this->target(ExportFormat::Xlsx);
        $result = $run->writeTo($target, static fn (): bool => true);
        @unlink($target);

        self::assertSame([ActionStatus::Failed, 'client_aborted', 500, 'failed'], [$result->status, $result->reason, $result->rows, $result->auditStatus]);
        self::assertSame($temporary, $this->temporaryDirectories());
    }

    public function testAPartlyCopiedWorkbookIsAFailedExportWithoutTemporaryFiles(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $this->record(new \DateTimeImmutable('-1 hour'), label: 'row');
        $temporary = $this->temporaryDirectories();
        ShortWriteStream::register();
        ShortWriteStream::$budget = 100; // the target takes only the first 100 bytes of the workbook

        $run = $this->exports()->startExecutions($this->filter(), ExportFormat::Xlsx, new ActionContext('cli:test', ActionSource::Cli));
        $result = $run->writeTo(ShortWriteStream::PROTOCOL.'://export.xlsx');

        self::assertSame([ActionStatus::Failed, 'export_failed', 'failed'], [$result->status, $result->reason, $result->auditStatus], 'never reported as a completely produced export');
        self::assertSame(100, ShortWriteStream::$written);
        self::assertSame($temporary, $this->temporaryDirectories(), 'no temporary XLSX directory remains');
    }

    public function testWithoutXlsxTheServiceRefusesItBeforeTheAuditEntry(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]], 'without_xlsx' => true]);
        $this->record(new \DateTimeImmutable('-1 hour'));
        self::assertSame(['csv', 'json'], array_keys($this->exports()->executionFormats()));
        try {
            $this->exports()->startExecutions($this->filter(), ExportFormat::Xlsx, new ActionContext('cli:test', ActionSource::Cli));
            self::fail('XLSX must be refused');
        } catch (ExportRefused $e) {
            self::assertSame('format_not_supported', $e->reason);
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_audit'), 'refused before the audit entry');
    }

    public function testInvalidUtf8IsProtectedToo(): void
    {
        self::assertSame("'=cmd\xff", FormulaGuard::text("=cmd\xff"));
        self::assertSame("'\xff=x", FormulaGuard::text("\xff=x"), 'not decidable: protected');
        self::assertSame('plain', FormulaGuard::text('plain'));
    }

    private function exports(): JournalExport
    {
        $exports = $this->service('mi_test.api.'.JournalExport::class);
        \assert($exports instanceof JournalExport);

        return $exports;
    }

    private function filter(): ExecutionFilter
    {
        return ExecutionFilter::fromQuery(['period' => '24h'], new \DateTimeImmutable(), new \DateTimeZone('UTC'));
    }

    private function target(ExportFormat $format): string
    {
        return $this->stateDir().'/export-'.bin2hex(random_bytes(4)).'.'.$format->value;
    }

    /**
     * @return list<string>
     */
    private function temporaryDirectories(): array
    {
        return glob(sys_get_temp_dir().'/messenger-insight-export-*') ?: [];
    }
}
