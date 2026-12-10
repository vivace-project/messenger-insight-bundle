<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use Symfony\Component\Process\Process;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * Coordinated recomputation with real parallel CLI processes (the native stampede protection is disabled in CLI): one
 * expensive computation, the other processes receive the last valid snapshot as stale with its original computed_at,
 * or "unavailable" while the first one is computed.
 *
 * Proves [test-plan/TM-68]
 */
final class SnapshotCoordinationProcessTest extends InsightTestCase
{
    public function testExactlyOneComputationUnderParallelCliProcesses(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $first = $this->parallel(6, 'cold', 300, 1500);
        self::assertSame(1, $this->computations(), 'one computation for six simultaneous requests without a snapshot');
        self::assertSame(1, \count(array_filter($first, static fn (array $r): bool => true === $r['computed_now'])));
        self::assertSame(['fresh' => 1, 'unavailable' => 5], self::states($first), 'the others: unavailable while computing (never an implicit zero)');

        // an expired snapshot: one recomputation, the others get the last valid one with its original computed_at
        $seed = $this->parallel(1, 'warm', 1, 0);
        $at = $seed[0]['computed_at'];
        usleep(1_200_000);
        $before = $this->computations();
        $second = $this->parallel(6, 'warm', 1, 1500);
        self::assertSame(1, $this->computations() - $before, 'one recomputation');
        self::assertSame(['fresh' => 1, 'stale' => 5], self::states($second));
        foreach ($second as $result) {
            if ('stale' === $result['state']) {
                self::assertSame($at, $result['computed_at'], 'stale keeps the original computed_at');
                self::assertSame('computing', $result['reason']);
            }
        }
    }

    /**
     * @return list<array{state: string, computed_now: bool, reason: ?string, computed_at: ?string}>
     */
    private function parallel(int $count, string $name, int $ttl, int $sleepMs): array
    {
        $processes = [];
        for ($i = 0; $i < $count; ++$i) {
            $process = new Process([\PHP_BINARY, \dirname(__DIR__).'/TestApplication/bin/console', 'mi-test:snapshot-probe', $name, (string) $ttl, (string) $sleepMs], null, [
                'MI_TEST_KERNEL_OPTIONS' => json_encode(array_diff_key($this->options, ['no_schema' => true, 'keep_state' => true]), \JSON_THROW_ON_ERROR),
            ], null, 60);
            $process->start();
            $processes[] = $process;
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $data = json_decode(trim($process->getOutput()), true, 8, \JSON_THROW_ON_ERROR);
            \assert(\is_array($data));
            $results[] = [
                'state' => \is_string($data['state'] ?? null) ? $data['state'] : '',
                'computed_now' => true === ($data['computed_now'] ?? null),
                'reason' => \is_string($data['reason'] ?? null) ? $data['reason'] : null,
                'computed_at' => \is_string($data['computed_at'] ?? null) ? $data['computed_at'] : null,
            ];
        }

        return $results;
    }

    private function computations(): int
    {
        $file = $this->stateDir().'/computations.log';

        return is_file($file) ? \count(array_filter(explode("\n", (string) file_get_contents($file)))) : 0;
    }

    /**
     * @param list<array{state: string, computed_now: bool, reason: ?string, computed_at: ?string}> $results
     *
     * @return array<string, int>
     */
    private static function states(array $results): array
    {
        $states = array_count_values(array_column($results, 'state'));
        ksort($states);

        return $states;
    }
}
