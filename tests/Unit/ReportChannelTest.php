<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReportChannel;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Report channel K2.
 *
 * Proves [test-plan/TM-04, TM-06]
 */
final class ReportChannelTest extends TestCase
{
    public function testReportIsStructuredVersionedAndRoundTrips(): void
    {
        $delivery = $this->delivery();
        $report = ExecutionReport::fromDelivery($delivery, 262144);
        self::assertNotNull($report);
        $array = $report->toArray();
        self::assertSame(1, $array['v']);
        array_walk_recursive($array, static fn (mixed $v) => self::assertFalse(\is_object($v), 'no objects in cache data'));
        $back = ExecutionReport::fromArray($array, $delivery->id);
        self::assertNotNull($back);
        $target = $this->delivery($delivery->id, getmypid() ?: 0);
        $back->applyTo($target);
        self::assertTrue($target->reportApplied);
        self::assertSame('Order 7', $target->execution?->label);
        self::assertSame(['order'], $target->execution->tags);
        self::assertSame(12, $target->execution->runMs);
    }

    public function testForeignOrMalformedReportsAreRejected(): void
    {
        $array = ExecutionReport::fromDelivery($this->delivery(), 262144)?->toArray();
        self::assertIsArray($array);
        $deliveryId = $array['delivery_id'];
        self::assertIsString($deliveryId);
        $execution = $array['execution'];
        self::assertIsArray($execution);
        self::assertNull(ExecutionReport::fromArray($array, 'other-delivery'), 'unmatched delivery id');
        self::assertNull(ExecutionReport::fromArray(['v' => 2] + $array, $deliveryId), 'unknown version');
        $broken = ['execution' => ['execution_id' => 'nope'] + $execution] + $array;
        self::assertNull(ExecutionReport::fromArray($broken, $deliveryId));
        $many = ['execution' => ['handlers' => array_fill(0, ExecutionReport::MAX_HANDLERS + 1, ['name' => 'h'])] + $execution] + $array;
        self::assertNull(ExecutionReport::fromArray($many, $deliveryId));
        self::assertNull(ExecutionReport::fromArray('serialized-object', $deliveryId));
    }

    public function testSizeLimitDropsOptionalCapturesThenGivesUp(): void
    {
        $delivery = $this->delivery();
        \assert(null !== $delivery->execution);
        $delivery->execution->payload = ['blob' => str_repeat('p', 30000)];
        $report = ExecutionReport::fromDelivery($delivery, 20000);
        self::assertNotNull($report);
        self::assertTrue($report->truncated);
        $execution = $report->toArray()['execution'];
        self::assertIsArray($execution);
        self::assertSame(['@truncated' => 'report_size'], $execution['payload']);
        self::assertNull(ExecutionReport::fromDelivery($delivery, 200), 'cannot be kept within the limit: not published');
    }

    public function testUntrackedDeliveryCarriesNoMessageDetails(): void
    {
        $delivery = new DeliveryContext('u1', 'async', Time::nowMs(), null, 1, TrackingDecision::untracked());
        $report = ExecutionReport::fromDelivery($delivery, 262144);
        self::assertNotNull($report);
        self::assertNull($report->toArray()['execution']);
    }

    public function testTakeReadsValidatesAndDeletes(): void
    {
        $channel = new ExecutionReportChannel(new ArrayAdapter(), 300);
        $delivery = $this->delivery();
        $report = ExecutionReport::fromDelivery($delivery, 262144);
        \assert(null !== $report);
        self::assertTrue($channel->publish($report));
        self::assertNotNull($channel->take($delivery->id));
        self::assertNull($channel->take($delivery->id), 'taken exactly once');
        self::assertSame(1, $channel->missing);
    }

    public function testExpiredReportIsNotTaken(): void
    {
        $channel = new ExecutionReportChannel(new ArrayAdapter(), 1);
        $delivery = $this->delivery();
        $report = ExecutionReport::fromDelivery($delivery, 262144);
        \assert(null !== $report);
        $channel->publish($report);
        usleep(1_100_000);
        self::assertNull($channel->take($delivery->id));
    }

    public function testCacheFailuresAreFailOpen(): void
    {
        $failing = new class extends ArrayAdapter {
            public bool $failDelete = false;
            public bool $failRead = false;

            public function getItem(mixed $key): \Symfony\Component\Cache\CacheItem
            {
                if ($this->failRead) {
                    throw new \RuntimeException('read');
                }

                return parent::getItem($key);
            }

            public function deleteItem(mixed $key): bool
            {
                if ($this->failDelete) {
                    throw new \RuntimeException('delete');
                }

                return parent::deleteItem($key);
            }
        };
        $channel = new ExecutionReportChannel($failing, 300);
        $delivery = $this->delivery();
        $report = ExecutionReport::fromDelivery($delivery, 262144);
        \assert(null !== $report);
        $channel->publish($report);
        $failing->failDelete = true;
        self::assertNotNull($channel->take($delivery->id), 'a failed delete keeps the read report');
        self::assertSame(1, $channel->deleteErrors);
        $failing->failRead = true;
        self::assertNull($channel->take('x'));
        self::assertSame(1, $channel->readErrors);
        self::assertFalse((new ExecutionReportChannel(null))->publish($report), 'no pool: no exception');
        $throwing = $this->createStub(CacheItemPoolInterface::class);
        $throwing->method('getItem')->willThrowException(new \RuntimeException('write'));
        self::assertFalse((new ExecutionReportChannel($throwing))->publish($report));
    }

    public function testPhysicalCleanupOfExpiredFilesystemEntries(): void
    {
        $dir = sys_get_temp_dir().'/mi-report-prune-'.bin2hex(random_bytes(4));
        $pool = new FilesystemAdapter('reports', 0, $dir);
        $channel = new ExecutionReportChannel($pool, 1, 0);
        $report = ExecutionReport::fromDelivery($this->delivery(), 262144);
        \assert(null !== $report);
        $channel->publish($report);
        $files = static fn (): int => \count(array_filter(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))), static fn (mixed $f): bool => $f instanceof \SplFileInfo && $f->isFile()));
        self::assertSame(1, $files());
        usleep(2_100_000);
        self::assertTrue($channel->pruneIfDue());
        self::assertSame(0, $files(), 'expired orphan physically removed');
        (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
    }

    private function delivery(?string $id = null, int $receiverPid = 999999): DeliveryContext
    {
        $decision = new TrackingDecision(true, true, true, false);
        $delivery = new DeliveryContext($id ?? bin2hex(random_bytes(16)), 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), $receiverPid, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 2, DispatchKind::Worker, 'App\\Order', 'async', Time::now(), 1, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $context->label = 'Order 7';
        $context->tags = ['order'];
        $context->runMs = 12;
        $context->handlers = [['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null, 'result' => ['ok' => true]]];
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true; // set together with the context's handler start in the executor
        $delivery->executorPid = 4242;

        return $delivery;
    }
}
