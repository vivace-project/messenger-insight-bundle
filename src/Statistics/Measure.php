<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Statistics;

/**
 * Average and maximum of the valid values of one measurement with the number of samples; null when no value exists
 * (never 0 for a missing value) [tech-decisions/TD-093].
 */
final readonly class Measure
{
    public function __construct(
        public ?float $average,
        public ?int $maximum,
        public int $samples,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null, 0);
    }

    public static function of(int $sum, int $samples, ?int $maximum): self
    {
        return 0 === $samples ? self::none() : new self($sum / $samples, $maximum, $samples);
    }

    /**
     * @return array{avg: ?float, max: ?int, n: int}
     */
    public function toArray(): array
    {
        return ['avg' => $this->average, 'max' => $this->maximum, 'n' => $this->samples];
    }

    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data) || !\is_int($data['n'] ?? null)) {
            throw new \UnexpectedValueException('Invalid measure snapshot.');
        }
        $avg = $data['avg'] ?? null;
        $max = $data['max'] ?? null;

        return new self(\is_int($avg) || \is_float($avg) ? (float) $avg : null, \is_int($max) ? $max : null, $data['n']);
    }
}
