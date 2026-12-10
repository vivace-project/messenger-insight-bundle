<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Messenger\Envelope;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\RecordedEventListeners;
use Vivace\MessengerInsightBundle\Tracking\TrackingDiagnostics;

/**
 * Capture, redaction, labels/tags and the public ExecutionRecordedEvent in the real flow.
 *
 * Proves [test-plan/TM-05, TM-20, TM-21, TM-106, TM-107]
 */
final class CaptureAndEventsTest extends InsightTestCase
{
    public function testCaptureIsOffByDefault(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new AsyncMessage('c-0'));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        self::assertNull($row['payload'], 'payload capture off by default');
        self::assertArrayNotHasKey('result', self::a(self::a($row, 'handlers'), 0), 'handler result capture off by default');
    }

    public function testPayloadResultsLabelAndTagsAreRedactedAndLimited(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new CaptureMessage('7', 'SECRET-payload', ['note' => 'contains SECRET-token']));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        self::assertSame('Order 7', $row['label']);
        self::assertSame(['order', 'order:export'], $row['tags']);
        self::assertSame('|order|order:export|', $row['tag_path']);
        self::assertSameJson(['id' => '7', 'secret' => '***', 'data' => ['note' => 'contains ***']], $row['payload'], 'redacted before persistence');
        self::assertSameJson(['status' => 'done', 'secret' => '***', 'data' => ['note' => 'contains ***']], self::a(self::a($row, 'handlers'), 0)['result']);
        self::assertStringNotContainsString('SECRET', (string) json_encode($row));
    }

    public function testErrorDetailsAreRedactedWithoutStackArguments(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new CaptureMessage('8', fail: true));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        self::assertSame(\RuntimeException::class, $row['error_class']);
        self::assertSame('capture failed *** in /srv/app/***.php', $row['error_message']);
        self::assertLessThanOrEqual(20, \count(self::a(self::a($row, 'error_details'), 'frames')));
        foreach (self::a(self::a($row, 'error_details'), 'frames') as $frame) {
            self::assertIsArray($frame);
            self::assertArrayNotHasKey('args', $frame);
        }
        self::assertStringNotContainsString('SECRET', (string) json_encode($row));
    }

    public function testRedactorFailureOmitsThePayloadButKeepsProcessing(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new CaptureMessage('redactor-fails'));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        self::assertSame('handled', $row['outcome']);
        self::assertNull($row['payload'], 'never stored unfiltered');
    }

    public function testDispatchStampsHavePriority(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new Envelope(new CaptureMessage('9'), [new LabelStamp('explicit label'), new TagsStamp('explicit'), new CapturePayloadStamp(false)]));
        $this->consume(['async'], 1);
        $row = $this->executions()[0];
        self::assertSame('explicit label', $row['label']);
        self::assertSame(['explicit', 'order', 'order:export'], $row['tags']);
        self::assertNull($row['payload'], 'explicit false wins over the attribute');
    }

    public function testEventAfterPersistenceAndListenerFailuresAreIsolated(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new CaptureMessage('listener-fails'));
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertSame(['handled'], self::col($rows, 'outcome'), 'a failing listener changes nothing');
        $listeners = $this->service(RecordedEventListeners::class);
        \assert($listeners instanceof RecordedEventListeners);
        self::assertCount(1, $listeners->events, 'the next listener is still called');
        $event = $listeners->events[0];
        self::assertSame($rows[0]['execution_id'], $event->executionId);
        self::assertSame(Outcome::Handled, $event->outcome);
        $diagnostics = $this->service('vivace_messenger_insight.diagnostics');
        \assert($diagnostics instanceof TrackingDiagnostics);
        self::assertSame(1, $diagnostics->eventListenerFailures);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_messages WHERE delivered_at IS NULL'), 'no reprocessing because of the listener');
    }
}
