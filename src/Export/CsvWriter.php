<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

use Vivace\Exporter\Writer\TypedWriterInterface;

/**
 * RFC 4180 CSV (comma, double quotes doubled, no backslash escape) in UTF-8 with a byte order mark, the header from the
 * keys of the first row, every value through FormulaGuard. The CsvWriter of vivace-project/exporter requires a one-character escape,
 * which corrupts values containing a backslash before a quote; the writer contract of the exporter is kept.
 *
 * @internal
 */
final class CsvWriter implements TypedWriterInterface
{
    /** @var resource|null */
    private $file;
    private bool $header = false;

    public function __construct(private readonly string $target)
    {
    }

    public function getDefaultMimeType(): string
    {
        return ExportFormat::Csv->contentType();
    }

    public function getFormat(): string
    {
        return ExportFormat::Csv->value;
    }

    public function open(): void
    {
        $file = fopen($this->target, 'w');
        if (false === $file) {
            throw new \RuntimeException('The export target cannot be opened.');
        }
        $this->file = $file;
        fwrite($file, "\u{feff}");
    }

    /**
     * @param array<string, mixed> $data
     */
    public function write(array $data): void
    {
        $file = $this->file ?? throw new \LogicException('The writer is not open.');
        if (!$this->header) {
            fputcsv($file, array_map(FormulaGuard::text(...), array_map('strval', array_keys($data))), ',', '"', '', "\r\n");
            $this->header = true;
        }
        if (false === fputcsv($file, array_map(FormulaGuard::cell(...), array_values($data)), ',', '"', '', "\r\n")) {
            throw new \RuntimeException('The export row could not be written.');
        }
    }

    /**
     * Ends an export that failed after it started: a last row marks the file as incomplete, so a consumer never takes a
     * cut file for a complete one.
     */
    public function abort(string $reason): void
    {
        if (null !== $this->file) {
            fputcsv($this->file, ['#export_incomplete', $reason], ',', '"', '', "\r\n");
            $this->close();
        }
    }

    public function close(): void
    {
        if (null !== $this->file) {
            fclose($this->file);
            $this->file = null;
        }
    }
}
