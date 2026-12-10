<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

use Vivace\MessengerInsightBundle\Statistics\GroupTable;
use Vivace\MessengerInsightBundle\Statistics\Kpis;
use Vivace\MessengerInsightBundle\Statistics\Measure;

/**
 * CSV of the filtered statistics group table as computed by StatisticsProvider: one row per group, then the separately
 * computed total (never a sum of overlapping root-tag groups), and a marker row when more groups exist than were
 * loaded. Rates with a denominator of 0 and averages without samples stay empty, never 0. Aggregates only, no
 * execution data, therefore no audit entry.
 */
final class StatisticsExport
{
    /**
     * @param string $sort one of GroupTable::SORTS, the order of the page
     */
    public function write(GroupTable $table, string $target, string $sort = 'attempts'): void
    {
        $writer = new CsvWriter($target);
        $writer->open();
        try {
            foreach ($table->sortedBy($sort) as $row) {
                $writer->write(self::row('group', '' === $row->key ? '-' : $row->key, $table->dimension, $row->kpis)); // "-": without transport or tags
            }
            $writer->write(self::row($table->overlapping ? 'total_separately_computed' : 'total', '', $table->dimension, $table->totals));
            if ($table->limitReached) {
                $marker = array_fill_keys(array_keys(self::row('', '', $table->dimension, $table->totals)), null);
                $marker['row_type'] = 'more_groups_not_shown';
                $writer->write($marker);
            }
        } finally {
            $writer->close();
        }
    }

    public static function filename(string $dimension): string
    {
        return \sprintf('messenger-insight-statistics-%s-%s.csv', $dimension, gmdate('Ymd\THis\Z'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(string $type, string $key, string $dimension, Kpis $kpis): array
    {
        $measure = static fn (string $name, Measure $m): array => [$name.'_avg' => null === $m->average ? null : round($m->average, 3), $name.'_max' => $m->maximum, $name.'_samples' => $m->samples];

        return [
            'row_type' => $type,
            $dimension => $key,
            'attempts' => $kpis->attempts(),
            'handled' => $kpis->handled,
            'retrying' => $kpis->retrying,
            'failed' => $kpis->failed,
            'skipped' => $kpis->skipped,
            'completion_failure_rate' => self::rate($kpis->completionFailureRate()),
            'attempt_failure_rate' => self::rate($kpis->attemptFailureRate()),
            'retry_rate' => self::rate($kpis->retryRate()),
            'throughput_per_minute' => null === $kpis->throughputPerMinute ? null : round($kpis->throughputPerMinute, 6),
        ] + $measure('wait_ms', $kpis->wait) + $measure('queue_latency_ms', $kpis->queueLatency) + $measure('run_ms', $kpis->run) + $measure('memory_bytes', $kpis->memory);
    }

    private static function rate(?float $rate): ?float
    {
        return null === $rate ? null : round($rate, 6);
    }
}
