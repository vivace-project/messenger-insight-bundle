<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

use Psr\Log\LoggerInterface;
use Vivace\Exporter\Writer\JsonWriter;
use Vivace\Exporter\Writer\TypedWriterInterface;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;

/**
 * A started export: its durable initial audit entry exists. writeTo() streams the rows to a target (a file or
 * php://output) and completes the audit entry with one summary (no exported rows). A failure after the start leaves a
 * visibly incomplete file (CSV marker row, unterminated JSON, no XLSX). It can be written once.
 */
final class ExportRun
{
    private bool $written = false;

    /**
     * @param \Closure(): iterable<array<string, mixed>> $rows
     */
    public function __construct(
        public readonly string $actionId,
        public readonly ExportFormat $format,
        public readonly string $filename,
        public readonly int $limit,
        public readonly bool $limited,
        private readonly \Closure $rows,
        private readonly AuditWriter $audit,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?string $temporaryDirectory = null,
    ) {
    }

    /**
     * @param ?\Closure(): bool $aborted checked after every batch of rows (e.g. connection_aborted() of the response)
     */
    public function writeTo(string $target, ?\Closure $aborted = null): ExportResult
    {
        if ($this->written) {
            throw new \LogicException('An export run is written only once.');
        }
        $this->written = true;
        $writer = $this->writer($target);
        $count = 0;
        $reason = 'exported';
        $error = null;
        try {
            $writer->open();
            foreach (($this->rows)() as $row) {
                $writer->write($row);
                ++$count;
                if (0 === $count % 500 && null !== $aborted && $aborted()) {
                    $reason = 'client_aborted';
                    break;
                }
            }
            if ('exported' === $reason) {
                $writer->close();
            }
        } catch (\Throwable $e) {
            $reason = 'export_failed';
            $error = $e::class;
        } finally {
            if ($writer instanceof XlsxWriter) {
                $writer->discard(); // temporary files never remain; a failed workbook is never written
            }
        }
        if ('export_failed' === $reason && $writer instanceof CsvWriter) {
            $writer->abort($reason); // JSON stays unterminated, no XLSX is written: none of them looks complete
        }
        $status = 'exported' === $reason ? ActionStatus::Success : ActionStatus::Failed;
        $audit = $this->audit->complete($this->actionId, $status->auditStatus(), array_filter([
            'reason' => $reason,
            'rows' => $count,
            'limited' => $this->limited,
            'delivery_confirmed' => false,
            'error_class' => $error,
        ], static fn (mixed $v): bool => null !== $v), $this->logger);

        return new ExportResult($status, $reason, $count, $this->limited, $this->actionId, $audit);
    }

    private function writer(string $target): TypedWriterInterface
    {
        return match ($this->format) {
            ExportFormat::Csv => new CsvWriter($target),
            ExportFormat::Json => new JsonWriter($target),
            ExportFormat::Xlsx => new XlsxWriter($target, $this->temporaryDirectory),
        };
    }
}
