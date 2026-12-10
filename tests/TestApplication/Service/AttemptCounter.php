<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

/**
 * Cross-process counter (file with flock) to make the first n processings of a message fail.
 */
final readonly class AttemptCounter
{
    public function __construct(private string $stateDir)
    {
    }

    public function increment(string $key): int
    {
        if (!is_dir($this->stateDir)) {
            @mkdir($this->stateDir, 0777, true);
        }
        $file = $this->stateDir.'/counter-'.hash('xxh3', $key);
        $handle = fopen($file, 'c+');
        if (false === $handle) {
            throw new \RuntimeException('counter not writable');
        }
        try {
            flock($handle, \LOCK_EX);
            $value = (int) stream_get_contents($handle) + 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $value);
            fflush($handle);
            flock($handle, \LOCK_UN);

            return $value;
        } finally {
            fclose($handle);
        }
    }
}
