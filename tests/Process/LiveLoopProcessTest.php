<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Process;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * The interactive view of messenger:insight in a real terminal (pseudo terminal): it redraws in a loop, ends with "q"
 * and with Ctrl+C (SIGINT) with exit code 0, and gives the terminal its mode back. Group "pty": a runner without
 * pseudo terminals excludes it explicitly (--exclude-group pty).
 *
 * Proves [test-plan/TM-83]
 */
#[Group('pty')]
final class LiveLoopProcessTest extends InsightTestCase
{
    protected function setUp(): void
    {
        if (!Process::isPtySupported()) {
            self::fail('A pseudo terminal is required for the interactive view.');
        }
    }

    public function testTheViewRedrawsAndEndsWithQ(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $input = new InputStream();
        $process = $this->live($input);
        $this->waitForFrames($process, 2);
        $input->write('q');
        $this->waitForEnd($process);

        self::assertSame(0, $process->getExitCode(), $process->getOutput());
        self::assertGreaterThanOrEqual(2, substr_count($process->getOutput(), "\033[H\033[2J"), 'redrawn in a loop');
        self::assertStringContainsString('MODE:icanon', $process->getOutput(), 'the terminal is back in canonical input mode');
    }

    public function testCtrlCEndsTheViewCleanly(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $input = new InputStream();
        $process = $this->live($input);
        $this->waitForFrames($process, 1);
        foreach ($this->children($process) as $pid) {
            posix_kill($pid, \SIGINT); // the view itself, not the shell around it
        }
        $this->waitForEnd($process);

        self::assertSame(0, $process->getExitCode(), $process->getOutput());
        self::assertStringContainsString('MODE:icanon', $process->getOutput(), 'the terminal mode was restored after the signal');
    }

    /**
     * The view in a pseudo terminal that starts in canonical input mode; after its end, the shell prints the mode:
     * "MODE:icanon" (restored) or "MODE:-icanon" (left in the raw mode of the view).
     */
    private function live(InputStream $input): Process
    {
        $console = escapeshellarg(\PHP_BINARY).' '.escapeshellarg(\dirname(__DIR__).'/TestApplication/bin/console');
        $process = Process::fromShellCommandline('stty icanon echo; '.$console.' messenger:insight --ansi; status=$?; echo "MODE:$(stty -a | tr " " "\n" | grep -Ex -- "-?icanon")"; exit $status', null, [
            'MI_TEST_KERNEL_OPTIONS' => json_encode(array_diff_key($this->options, ['no_schema' => true, 'keep_state' => true]), \JSON_THROW_ON_ERROR),
        ], null, 30);
        $process->setPty(true);
        $process->setInput($input);
        $process->start();

        return $process;
    }

    /**
     * Waits for the end with a hard limit; a view that keeps running is ended and the test fails.
     */
    private function waitForEnd(Process $process): void
    {
        $deadline = microtime(true) + 15;
        while ($process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        if ($process->isRunning()) {
            foreach ($this->children($process) as $pid) {
                posix_kill($pid, \SIGKILL);
            }
            $process->stop(1, \SIGKILL);
            self::fail('The view did not end: '.$process->getOutput());
        }
    }

    /**
     * @return list<int> the processes started by the shell of the given process (from /proc; pgrep elsewhere)
     */
    private function children(Process $process): array
    {
        $pid = $process->getPid();
        if (null === $pid) {
            return [];
        }
        if (!is_dir('/proc')) {
            return array_values(array_map('intval', array_filter(explode("\n", (string) shell_exec('pgrep -P '.$pid)), 'is_numeric')));
        }
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            $stat = @file_get_contents($file);
            // pid (comm) state ppid ...: the command name may contain spaces and parentheses
            if (\is_string($stat) && 1 === preg_match('/\) \S+ (\d+) /', (string) strrchr($stat, ')') ?: '', $match) && (int) $match[1] === $pid) {
                $children[] = (int) basename(\dirname($file));
            }
        }

        return $children;
    }

    private function waitForFrames(Process $process, int $frames): void
    {
        $deadline = microtime(true) + 30;
        while (substr_count($process->getOutput(), "\033[H\033[2J") < $frames) {
            if (!$process->isRunning() || microtime(true) > $deadline) {
                foreach ($this->children($process) as $pid) {
                    posix_kill($pid, \SIGKILL); // no view left holding the pseudo terminal
                }
                $process->stop(1, \SIGKILL);
                self::fail('The view did not draw '.$frames.' frame(s): '.$process->getOutput());
            }
            usleep(100_000);
        }
    }
}
