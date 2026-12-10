<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

/**
 * Row limits per format (export.csv_limit, export.json_limit, export.xlsx_limit).
 */
final readonly class ExportLimits
{
    public function __construct(
        public int $csv = 100000,
        public int $json = 100000,
        public int $xlsx = 25000,
    ) {
    }

    /**
     * @param array{csv_limit: int, json_limit: int, xlsx_limit: int} $config
     */
    public static function fromConfig(array $config): self
    {
        return new self($config['csv_limit'], $config['json_limit'], $config['xlsx_limit']);
    }

    public function of(ExportFormat $format): int
    {
        return match ($format) {
            ExportFormat::Csv => $this->csv,
            ExportFormat::Json => $this->json,
            ExportFormat::Xlsx => $this->xlsx,
        };
    }
}
