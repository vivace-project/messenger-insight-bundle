<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Statistics\GroupRow;
use Vivace\MessengerInsightBundle\Statistics\GroupTable;
use Vivace\MessengerInsightBundle\Statistics\Kpis;
use Vivace\MessengerInsightBundle\Statistics\Measure;

/**
 * Sorting of the loaded statistics groups by one key figure: descending, unknown values (no denominator, no samples)
 * last, ties by attempts and key; the default order stays attempts.
 *
 * Proves [test-plan/TM-66]
 */
final class GroupTableTest extends TestCase
{
    public function testRowsAreSortedByTheChosenKeyFigureWithUnknownValuesLast(): void
    {
        $table = new GroupTable(GroupTable::CLASS_, [
            new GroupRow('A', $this->kpis(handled: 8, failed: 2, run: 10)),
            new GroupRow('B', $this->kpis(handled: 1, failed: 3, run: null)),
            new GroupRow('C', $this->kpis(handled: 0, failed: 0, skipped: 4, run: 50)),
            new GroupRow('D', $this->kpis(handled: 5, failed: 0, run: 50)),
        ], $this->kpis(handled: 14, failed: 5, run: 30), false, false);

        self::assertSame(['A', 'D', 'B', 'C'], $this->keys($table->sortedBy('attempts')));
        self::assertSame(['B', 'A', 'D', 'C'], $this->keys($table->sortedBy('failed')), 'ties by attempts (skips are no attempts)');
        self::assertSame(['B', 'A', 'D', 'C'], $this->keys($table->sortedBy('attempt_failure_rate')), 'C has no attempts: rate unknown, last');
        self::assertSame(['D', 'A', 'B', 'C'], $this->keys($table->sortedBy('run')), 'B and C have no run sample: last, by attempts');
        self::assertSame(['A', 'D', 'B', 'C'], $this->keys($table->sortedBy('unknown')), 'an unknown key figure falls back to attempts');
        self::assertSame(['A', 'B', 'C', 'D'], $this->keys($table->rows), 'the table itself is unchanged');
    }

    private function kpis(int $handled = 0, int $failed = 0, int $skipped = 0, ?int $run = null): Kpis
    {
        $measure = null === $run ? Measure::none() : Measure::of($run * ($handled + $failed), $handled + $failed, $run);

        return new Kpis($handled, $failed, 0, $skipped, null, Measure::none(), Measure::none(), $measure, Measure::none());
    }

    /**
     * @param list<GroupRow> $rows
     *
     * @return list<string>
     */
    private function keys(array $rows): array
    {
        return array_map(static fn (GroupRow $row): string => $row->key, $rows);
    }
}
