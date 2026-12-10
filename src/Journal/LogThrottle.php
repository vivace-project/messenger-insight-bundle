<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Journal;

/**
 * Throttling of repeated identical journal diagnostics: the first occurrence of a key is logged, further
 * occurrences within $windowSeconds are only counted; the next admitted entry reports how many were suppressed.
 * Bounded memory: at most $maxKeys keys, the oldest is forgotten first. Process-local, no configuration.
 *
 * @internal
 */
final class LogThrottle
{
    /** @var array<string, array{0: int, 1: int}> key => [last logged (ns), suppressed since] */
    private array $keys = [];
    public int $suppressed = 0;
    /** @var \Closure(): int monotonic nanoseconds */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock monotonic nanoseconds, injectable for tests
     */
    public function __construct(
        private readonly int $windowSeconds = 60,
        private readonly int $maxKeys = 64,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
    }

    /**
     * @return int|null null: suppress this entry; otherwise log it, the value is the number suppressed since the last
     *                  logged entry of this key
     */
    public function admit(string $key): ?int
    {
        $now = ($this->clock)();
        if (isset($this->keys[$key])) {
            [$last, $suppressed] = $this->keys[$key];
            if ($now - $last < $this->windowSeconds * 1_000_000_000) {
                $this->keys[$key] = [$last, $suppressed + 1];
                ++$this->suppressed;

                return null;
            }
            unset($this->keys[$key]);
            $this->keys[$key] = [$now, 0];

            return $suppressed;
        }
        if (\count($this->keys) >= $this->maxKeys) {
            unset($this->keys[array_key_first($this->keys)]);
        }
        $this->keys[$key] = [$now, 0];

        return 0;
    }
}
