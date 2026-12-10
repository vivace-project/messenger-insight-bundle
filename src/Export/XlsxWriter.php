<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Vivace\Exporter\Writer\TypedWriterInterface;

/**
 * Memory-bounded XLSX through OpenSpout: rows are written to a temporary sheet file, zipped at close and then copied
 * to the target. Text values are written as text cells (never as formulas) and additionally protected by FormulaGuard;
 * numbers as numbers. The temporary directory is removed on close, on discard and at the end of the process. The
 * The XlsxWriter of vivace-project/exporter builds the whole workbook in memory (PhpSpreadsheet) and is therefore not used. OpenSpout and
 * ext-zip are optional: without them, XLSX is not offered (available()).
 *
 * @internal
 */
final class XlsxWriter implements TypedWriterInterface
{
    private ?Writer $writer = null;
    private ?string $directory = null;
    private bool $header = false;

    public function __construct(
        private readonly string $target,
        private readonly ?string $temporaryDirectory = null,
    ) {
    }

    /**
     * Whether XLSX can be written: the optional openspout/openspout package and ext-zip (an application may have
     * disabled the platform check of Composer).
     */
    public static function available(): bool
    {
        return class_exists(Writer::class) && \extension_loaded('zip');
    }

    public function getDefaultMimeType(): string
    {
        return ExportFormat::Xlsx->contentType();
    }

    public function getFormat(): string
    {
        return ExportFormat::Xlsx->value;
    }

    public function open(): void
    {
        $directory = ($this->temporaryDirectory ?? sys_get_temp_dir()).'/messenger-insight-export-'.bin2hex(random_bytes(8));
        if (!mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new \RuntimeException('The temporary export directory cannot be created.');
        }
        $this->directory = $directory;
        register_shutdown_function(static fn () => self::remove($directory)); // also after a fatal error or an abort
        $writer = new Writer(new Options(tempFolder: $directory));
        $writer->openToFile($directory.'/export.xlsx');
        $this->writer = $writer;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function write(array $data): void
    {
        $writer = $this->writer ?? throw new \LogicException('The writer is not open.');
        if (!$this->header) {
            $writer->addRow(new Row(array_map(static fn (string|int $key): Cell => new Cell\StringCell(FormulaGuard::text((string) $key)), array_keys($data))));
            $this->header = true;
        }
        $cells = [];
        foreach ($data as $value) {
            $value = FormulaGuard::cell($value);
            $cells[] = match (true) {
                null === $value => new Cell\EmptyCell(null),
                \is_int($value) || \is_float($value) => new Cell\NumericCell($value),
                default => new Cell\StringCell($value),
            };
        }
        $writer->addRow(new Row($cells));
    }

    public function close(): void
    {
        $writer = $this->writer ?? throw new \LogicException('The writer is not open.');
        $this->writer = null;
        try {
            $writer->close();
            $file = (string) $this->directory.'/export.xlsx';
            $size = filesize($file);
            $source = fopen($file, 'r');
            $target = fopen($this->target, 'w');
            if (false === $size || false === $source || false === $target) {
                throw new \RuntimeException('The export cannot be copied to its target.');
            }
            $copied = stream_copy_to_stream($source, $target);
            fclose($source);
            $closed = fclose($target);
            if ($copied !== $size || !$closed) {
                // a partly copied workbook is never reported as a completely produced export
                throw new \RuntimeException('The export was not copied completely to its target.');
            }
        } finally {
            $this->discard();
        }
    }

    /**
     * Ends the writer without output and removes every temporary file (errors, aborts).
     */
    public function discard(): void
    {
        if (null !== $this->writer) {
            try {
                $this->writer->close();
            } catch (\Throwable) {
                // the temporary directory is removed anyway
            }
            $this->writer = null;
        }
        if (null !== $this->directory) {
            self::remove($this->directory);
            $this->directory = null;
        }
    }

    public function __destruct()
    {
        $this->discard();
    }

    private static function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
