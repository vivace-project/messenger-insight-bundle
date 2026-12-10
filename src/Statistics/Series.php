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
 * A time series of at most 120 buckets in the application time zone; empty buckets are contained (a gap is no missing
 * value). Units: 5min, hour, day, week.
 */
final readonly class Series
{
    public const int MAX_BUCKETS = 120;

    /**
     * @param list<Bucket> $buckets
     */
    public function __construct(
        public string $unit,
        public string $timezone,
        public array $buckets,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['unit' => $this->unit, 'zone' => $this->timezone, 'buckets' => array_map(static fn (Bucket $b): array => [$b->start->getTimestamp(), $b->end->getTimestamp(), $b->counts], $this->buckets)];
    }

    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data) || !\is_string($data['unit'] ?? null) || !\is_string($data['zone'] ?? null) || !\is_array($data['buckets'] ?? null)) {
            throw new \UnexpectedValueException('Invalid series snapshot.');
        }
        $zone = new \DateTimeZone($data['zone']);
        $utc = new \DateTimeZone('UTC');
        $buckets = [];
        foreach ($data['buckets'] as $b) {
            if (!\is_array($b) || !\is_int($b[0] ?? null) || !\is_int($b[1] ?? null) || !\is_array($b[2] ?? null)) {
                throw new \UnexpectedValueException('Invalid series snapshot.');
            }
            $counts = [];
            foreach ($b[2] as $outcome => $n) {
                if (\is_string($outcome) && \is_int($n)) {
                    $counts[$outcome] = $n;
                }
            }
            $start = (new \DateTimeImmutable('@'.$b[0]))->setTimezone($utc);
            $buckets[] = new Bucket($start, (new \DateTimeImmutable('@'.$b[1]))->setTimezone($utc), $start->setTimezone($zone), $counts);
        }

        return new self($data['unit'], $data['zone'], $buckets);
    }

    public function maximum(): int
    {
        return [] === $this->buckets ? 0 : max(array_map(static fn (Bucket $b): int => $b->total(), $this->buckets));
    }
}
