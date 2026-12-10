<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Doctrine\DBAL\Connection;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeMsType;
use Vivace\MessengerInsightBundle\Doctrine\UtcDateTimeSecondType;

/**
 * Current pause of a schedule or task scope (one row of messenger_schedule_pause). Expiry is evaluated on read.
 */
final readonly class PauseRow
{
    public function __construct(
        public string $scheduleName,
        public ?string $taskId,
        public string $scopeKey,
        public \DateTimeImmutable $pausedAt,
        public string $pausedBy,
        public ?string $reason,
        public ?\DateTimeImmutable $resumeAt,
        public int $skippedCount,
        public ?\DateTimeImmutable $lastSkippedAt,
    ) {
    }

    public function isActive(\DateTimeImmutable $now): bool
    {
        return null === $this->resumeAt || $this->resumeAt > $now;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, Connection $connection): self
    {
        $pausedAt = $connection->convertToPHPValue($row['paused_at'] ?? null, UtcDateTimeMsType::NAME);
        if (!$pausedAt instanceof \DateTimeImmutable) {
            throw new \UnexpectedValueException('A pause row without pause time.');
        }
        $resumeAt = $connection->convertToPHPValue($row['resume_at'] ?? null, UtcDateTimeSecondType::NAME);
        $last = $connection->convertToPHPValue($row['last_skipped_at'] ?? null, UtcDateTimeMsType::NAME);
        $task = $row['task_id'] ?? null;
        $reason = $row['reason'] ?? null;

        return new self(
            self::text($row['schedule_name'] ?? null),
            \is_string($task) ? $task : null,
            self::text($row['scope_key'] ?? null),
            $pausedAt,
            self::text($row['paused_by'] ?? null),
            \is_string($reason) ? $reason : null,
            $resumeAt instanceof \DateTimeImmutable ? $resumeAt : null,
            is_numeric($row['skipped_count'] ?? null) ? (int) $row['skipped_count'] : 0,
            $last instanceof \DateTimeImmutable ? $last : null,
        );
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : (\is_scalar($value) ? (string) $value : '');
    }
}
