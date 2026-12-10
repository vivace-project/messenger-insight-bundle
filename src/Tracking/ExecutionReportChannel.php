<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\PruneableInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;

/**
 * Report channel: the executor publishes the report of each delivery under its
 * delivery id, on success and on failure; the receiving process takes it after the native outcome observation.
 *  - take(): read, strict validation (same delivery id, version, types), delete; a failed delete keeps the read
 *    report (the orphan becomes unreadable after the TTL), it can never produce a second execution;
 *  - stored as plain array (no object deserialization); TTL starts when the finished report is written;
 *  - fail-open everywhere: cache errors never change the native processing;
 *  - physical cleanup of expired entries through the native prune of pruneable pools (filesystem), throttled.
 * Sequential workers never use this channel.
 *
 * @internal
 */
final class ExecutionReportChannel
{
    private const string PREFIX = 'mi_report_';
    public int $published = 0;
    public int $taken = 0;
    public int $missing = 0;
    public int $rejected = 0;
    /** queue differences of taken reports that contradicted the queue time rules and were taken over as unknown */
    public int $contradictoryTimes = 0;
    public int $writeErrors = 0;
    public int $readErrors = 0;
    public int $deleteErrors = 0;
    public int $prunes = 0;
    private ?int $lastPruneNs = null;

    public function __construct(
        private readonly ?CacheItemPoolInterface $pool,
        private readonly int $ttl = 300,
        private readonly int $pruneInterval = 300,
        private readonly int $maxBytes = 262144,
        private readonly Limits $limits = new Limits(),
    ) {
    }

    public static function key(string $deliveryId): string
    {
        return self::PREFIX.preg_replace('/[^A-Za-z0-9_.]/', '_', $deliveryId);
    }

    public function publish(ExecutionReport $report): bool
    {
        if (null === $this->pool) {
            ++$this->writeErrors;

            return false;
        }
        try {
            $item = $this->pool->getItem(self::key($report->deliveryId));
            $item->set($report->toArray());
            $item->expiresAfter($this->ttl);
            if ($this->pool->save($item)) {
                ++$this->published;

                return true;
            }
        } catch (\Throwable) {
        }
        ++$this->writeErrors;

        return false;
    }

    /**
     * @param TrackingDecision|null $receiving capture and tracking policy of the receiving delivery
     */
    public function take(string $deliveryId, ?TrackingDecision $receiving = null): ?ExecutionReport
    {
        if (null === $this->pool) {
            ++$this->readErrors;

            return null;
        }
        $key = self::key($deliveryId);
        try {
            $item = $this->pool->getItem($key);
            if (!$item->isHit()) {
                ++$this->missing;

                return null;
            }
            $data = $item->get();
        } catch (\Throwable) {
            ++$this->readErrors;

            return null;
        }
        try {
            if (!$this->pool->deleteItem($key)) {
                ++$this->deleteErrors;
            }
        } catch (\Throwable) {
            ++$this->deleteErrors;
        }
        $report = ExecutionReport::fromArray($data, $deliveryId, $this->maxBytes, $this->limits, $receiving);
        if (null === $report) {
            ++$this->rejected;

            return null;
        }
        ++$this->taken;
        $this->contradictoryTimes += $report->contradictoryTimes;

        return $report;
    }

    /**
     * Physical cleanup of expired report entries (filesystem pool), at most every $pruneInterval seconds.
     */
    public function pruneIfDue(): bool
    {
        if (!$this->pool instanceof PruneableInterface) {
            return false;
        }
        $now = hrtime(true);
        if (null !== $this->lastPruneNs && $now - $this->lastPruneNs < $this->pruneInterval * 1_000_000_000) {
            return false;
        }
        $this->lastPruneNs = $now;
        try {
            $this->pool->prune();
            ++$this->prunes;

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
