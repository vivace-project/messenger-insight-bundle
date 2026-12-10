<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReportChannel;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDiagnostics;
use Vivace\MessengerInsightBundle\Tracking\TrackingPolicy;

/**
 * Both sides of the K2 report channel in one PHPUnit process (complements the real process test
 * WorkerProcessTest, whose executor code is not visible to the coverage measurement): the executor side is simulated by
 * a delivery whose receiving process id differs from the current one.
 *
 * Proves [test-plan/TM-05, TM-13, TM-14]
 */
final class ReceivingProcessReportTest extends InsightTestCase
{
    public function testReceivingProcessTakesOverTheExecutorReport(): void
    {
        $this->bootApp();
        $id = bin2hex(random_bytes(16));
        $message = new AsyncMessage('k2-in-process');

        // executor: claims its copy of the delivery, runs the handler, publishes the report instead of writing
        $executorCopy = $this->delivery($id, $message, (getmypid() ?: 0) + 100_000);
        $this->bus()->dispatch(new Envelope($message, [new ReceivedStamp('async'), new ConsumedByWorkerStamp(), new DeliveryStamp($executorCopy)]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_execution'), 'the executor does not write the journal');
        self::assertNotNull($executorCopy->execution);

        // receiving process: observes the native outcome and takes over the report
        $own = $this->delivery($id, $message, getmypid() ?: 0);
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent(new Envelope($message, [new ReceivedStamp('async'), new DeliveryStamp($own)]), 'async'));
        self::assertTrue($own->reportApplied);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertSame('handled', self::s($rows[0], 'outcome'));
        self::assertSame(1, self::i($rows[0], 'attempt'));
        self::assertSame('async', self::s($rows[0], 'transport'));
        $handler = self::a($rows[0], 'handlers')[0] ?? null;
        self::assertIsArray($handler);
        self::assertSame('success', self::s($handler, 'status'));
        self::assertStringContainsString('>', (string) self::s($rows[0], 'worker'), 'receiving and executing process both named');
        $channel = $this->service('vivace_messenger_insight.report_channel');
        \assert($channel instanceof ExecutionReportChannel);
        self::assertNull($channel->take($id), 'report deleted after the takeover');
    }

    public function testMissingReportWithHandlerFailedExceptionGivesAReducedExecution(): void
    {
        $this->bootApp();
        $message = new AsyncMessage('k2-reduced');
        $own = $this->delivery(bin2hex(random_bytes(16)), $message, getmypid() ?: 0);
        $envelope = new Envelope($message, [new ReceivedStamp('async'), new DeliveryStamp($own)]);
        $error = new HandlerFailedException($envelope, ['App\Handler::__invoke' => new \DomainException('lost SECRET')]);
        $event = new WorkerMessageFailedEvent($envelope, 'async', $error);
        $this->dispatcher()->dispatch($event);
        self::assertTrue($event->willRetry(), 'native retry strategy of "async" (max_retries 2)');
        self::assertTrue($own->reportMissing);
        $rows = $this->executions();
        self::assertCount(1, $rows, 'positive handler proof by the native HandlerFailedException');
        self::assertSame('retrying', self::s($rows[0], 'outcome'), 'outcome from the native retry decision');
        $handlers = self::a($rows[0], 'handlers');
        self::assertSameJson(['name' => 'App\Handler::__invoke', 'status' => 'failed', 'run_ms' => null, 'error_class' => \DomainException::class], $handlers[0] ?? null);
        self::assertStringNotContainsString('>', (string) self::s($rows[0], 'worker'), 'executor unknown: no invented process');
        self::assertSame(1, $this->diagnostics()->reducedExecutions);
    }

    public function testMissingReportWithoutHandlerProofCreatesNoExecution(): void
    {
        $this->bootApp();
        $message = new AsyncMessage('k2-unclassified');
        $own = $this->delivery(bin2hex(random_bytes(16)), $message, getmypid() ?: 0);
        $envelope = new Envelope($message, [new ReceivedStamp('async'), new DeliveryStamp($own)]);
        $this->dispatcher()->dispatch(new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException('executor crashed')));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_execution'), 'no execution without handler proof');
        self::assertFalse($own->handlerStarted, 'no handler start without positive proof (audit mutation 20b)');
        self::assertSame(1, $this->diagnostics()->unclassifiedRetrying + $this->diagnostics()->unclassifiedFailed);

        $handled = $this->delivery(bin2hex(random_bytes(16)), $message, getmypid() ?: 0);
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent(new Envelope($message, [new ReceivedStamp('async'), new DeliveryStamp($handled)]), 'async'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_execution'));
        self::assertSame(1, $this->diagnostics()->unclassifiedHandled);
    }

    /**
     * The report in the cache (inter-process data) contains redacted, limited data only; the
     * raw exception text of a failing handler never leaves the executor.
     */
    public function testExecutorReportContainsNoUnredactedData(): void
    {
        $this->bootApp(['insight' => ['tracking' => ['capture_payload' => true, 'capture_handler_results' => true]]]);
        $pid = (getmypid() ?: 0) + 100_000;
        $success = new CaptureMessage('k2-redacted', 'SECRET-payload', ['token' => 'SECRET-token']);
        $successDelivery = $this->delivery(bin2hex(random_bytes(16)), $success, $pid);
        $this->bus()->dispatch(new Envelope($success, [new ReceivedStamp('async'), new ConsumedByWorkerStamp(), new DeliveryStamp($successDelivery)]));
        $failure = new AsyncMessage('k2-failing', failTimes: 1);
        $failureDelivery = $this->delivery(bin2hex(random_bytes(16)), $failure, $pid);
        try {
            $this->bus()->dispatch(new Envelope($failure, [new ReceivedStamp('async'), new ConsumedByWorkerStamp(), new DeliveryStamp($failureDelivery)]));
            self::fail('handler failure expected');
        } catch (HandlerFailedException) {
        }
        $files = $this->reportFiles();
        self::assertCount(2, $files, 'both reports published to the filesystem pool');
        foreach ($files as $file) {
            $raw = (string) file_get_contents($file);
            self::assertStringNotContainsString('SECRET', $raw, 'no unredacted payload, result or exception text in the report cache');
            self::assertLessThan(262_144, \strlen($raw));
        }
        $channel = $this->service('vivace_messenger_insight.report_channel');
        \assert($channel instanceof ExecutionReportChannel);
        $report = $channel->take($successDelivery->id)?->toArray();
        self::assertIsArray($report);
        self::assertStringContainsString('***', (string) json_encode($report), 'payload captured after redaction');
    }

    /**
     * @return list<string>
     */
    private function reportFiles(): array
    {
        $kernel = $this->service('kernel');
        \assert($kernel instanceof \Symfony\Component\HttpKernel\KernelInterface);
        $dir = $kernel->getCacheDir();
        $files = [];
        if (!is_dir($dir.'/pools')) {
            return [];
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir.'/pools', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function delivery(string $id, object $message, int $receiverPid): DeliveryContext
    {
        $policy = $this->service('vivace_messenger_insight.policy');
        \assert($policy instanceof TrackingPolicy);
        $decision = $policy->decide(new Envelope($message), DispatchKind::Worker);
        self::assertTrue($decision->tracked);

        return new DeliveryContext($id, 'async', Time::nowMs(), null, $receiverPid, $decision);
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->service('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }

    private function diagnostics(): TrackingDiagnostics
    {
        $diagnostics = $this->service('vivace_messenger_insight.diagnostics');
        \assert($diagnostics instanceof TrackingDiagnostics);

        return $diagnostics;
    }
}
