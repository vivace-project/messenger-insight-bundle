<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;

/**
 * The queue time of a regular business retry is the observed
 * begin of the retry send (taken at the early worker failure event), not the original send. Before the correction the
 * early listener asked willRetry(), which the native retry listener sets only later: every retry kept the original
 * queue time and its wait time contained the previous processing.
 */
final class RetryQueueTimeTest extends InsightTestCase
{
    public function testARetryHasItsOwnQueueTime(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('rq1', failTimes: 1, sleepMs: 120));
        $this->consume(['async'], 2);
        $rows = $this->executions();
        self::assertSame(['retrying', 'handled'], self::col($rows, 'outcome'));
        self::assertGreaterThan(self::ms($rows[0], 'queued_at'), self::ms($rows[1], 'queued_at'), 'the retry was queued again');
        self::assertGreaterThanOrEqual(self::ms($rows[0], 'started_at') + 100, self::ms($rows[1], 'queued_at'), 'queued after the failed processing of 120 ms');
        // the wait time counts from the retry's own queue time (queued after the failed processing, see above), so it
        // cannot contain that processing; an absolute bound would measure only how fast the worker picks the retry up
        self::assertSame(self::ms($rows[1], 'received_at') - self::ms($rows[1], 'queued_at'), (int) self::s($rows[1], 'wait_ms'), 'the wait time of the retry counts from its own queue time');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function ms(array $row, string $key): int
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', (string) self::s($row, $key), new \DateTimeZone('UTC'));
        self::assertNotFalse($date, $key);

        return (int) $date->format('Uv');
    }
}
