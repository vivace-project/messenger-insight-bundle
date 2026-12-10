<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Psr\Log\AbstractLogger;

/**
 * Collects log records in memory and appends them as JSON lines to the state directory (process tests). Test-internal
 * fault injection: with the file "logger-throws" in the state directory, Insight's own log calls throw.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function __construct(private readonly string $stateDir)
    {
    }

    public int $thrown = 0;

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if (str_starts_with((string) $message, 'Messenger Insight') && is_file($this->stateDir.'/logger-throws')) {
            ++$this->thrown;

            throw new \RuntimeException('logger down');
        }
        $context = array_filter($context, is_string(...), \ARRAY_FILTER_USE_KEY);
        $record = ['level' => \is_scalar($level) ? (string) $level : 'unknown', 'message' => (string) $message, 'context' => array_map(static fn (mixed $v): mixed => \is_scalar($v) || null === $v ? $v : get_debug_type($v), $context)];
        $this->records[] = $record;
        if (false !== getenv('MI_TEST_BOUNDED_COLLECTORS')) {
            $this->records = \array_slice($this->records, -50); // long runs: the test collector must not distort memory
        }
        if (\in_array($level, ['debug', 'info'], true)) {
            return;
        }
        if (is_dir($this->stateDir)) {
            @file_put_contents($this->stateDir.'/log.jsonl', json_encode($record)."\n", \FILE_APPEND | \LOCK_EX);
        }
    }
}
