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
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Journal\ExecutionMode;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecord;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Journal\RecordResult;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\BoundaryMessage;

/**
 * Boundary values in the actually persisted journal row. Runs in the integration suite locally (SQLite)
 * and in every server run against the isolated MySQL / MariaDB test database, so the server's own
 * type, charset and JSON checks apply - no conclusion from the local normalizer alone.
 */
final class PersistenceBoundaryTest extends InsightTestCase
{
    public function testInvalidUtf8CollidingKeysLongIdsAndLargeLabelsAreStoredSafely(): void
    {
        $this->bootApp();
        $data = ["k\xFF" => 1, "k\xFE" => 2, 'value' => "a\xFFb", 'unicode' => "ä/€\u{2028}\"\\"];
        $label = "Label \xFF ".str_repeat('ü', 600);
        $this->bus()->dispatch(new Envelope(new BoundaryMessage($data), [new CapturePayloadStamp(true), new CaptureHandlerResultsStamp(true), new LabelStamp($label), new TagsStamp('order'), new MessageIdStamp(str_repeat('m', 300))]));
        $rows = $this->executions();
        self::assertCount(1, $rows, 'execution stored despite invalid UTF-8, colliding keys and oversized values');
        $row = $rows[0];
        $storedLabel = (string) self::s($row, 'label');
        self::assertTrue(mb_check_encoding($storedLabel, 'UTF-8'));
        self::assertLessThanOrEqual(500, mb_strlen($storedLabel));
        self::assertNull($row['message_id'], 'overlong native id is unknown, never truncated into another id');
        $payload = $row['payload'];
        fwrite(\STDERR, "\n[measurement] stored payload: ".json_encode($payload)."\n");
        self::assertIsArray($payload);
        $stored = $payload['data'] ?? null;
        self::assertIsArray($stored);
        self::assertSame("ä/€\u{2028}\"\\", $stored['unicode'] ?? null, 'Unicode and JSON escaping survive the server JSON storage');
        self::assertSame(['@type' => 'binary', 'bytes' => 3], $stored['value'] ?? null, 'invalid UTF-8 value replaced by a marker, never stored raw');
        self::assertSame(1, $stored['k?'] ?? null, 'colliding keys after scrubbing: the first is kept');
        self::assertTrue($stored[Normalizer::TRUNCATED] ?? false, 'the dropped colliding key is marked');
        self::assertSame(['order'], $row['tags']);
        $handlers = $row['handlers'];
        self::assertIsArray($handlers);
        self::assertIsArray($handlers[0] ?? null);
        self::assertSame('success', $handlers[0]['status'] ?? null);
    }

    public function testErrorMessageAndDetailsLimitsHoldInTheStoredRow(): void
    {
        $this->bootApp();
        try {
            $this->bus()->dispatch(new BoundaryMessage(failure: str_repeat('Fehler € ', 4_000)));
            self::fail('handler failure expected');
        } catch (HandlerFailedException) {
        }
        $rows = $this->executions();
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame('failed', $row['outcome']);
        $message = (string) self::s($row, 'error_message');
        self::assertLessThanOrEqual(8_192, \strlen($message), 'error_message within 8192 bytes');
        self::assertStringEndsWith('...', $message);
        self::assertTrue(mb_check_encoding($message, 'UTF-8'), 'cut on a character boundary');
        $details = $row['error_details'];
        self::assertIsArray($details);
        $encoded = Normalizer::encode($details);
        self::assertNotNull($encoded);
        self::assertLessThanOrEqual(32_768, \strlen($encoded), 'error_details within 32768 bytes in the journal encoding');
        self::assertSame('RuntimeException', $row['error_class']);
        self::assertNotEmpty($row['handlers']);
    }

    public function testOversizedPayloadIsOmittedVisiblyAndTheRestIsKept(): void
    {
        $this->bootApp(['insight' => ['limits' => ['payload_bytes' => 200]]]);
        $this->bus()->dispatch(new Envelope(new BoundaryMessage(['blob' => str_repeat('x', 5_000)]), [new CapturePayloadStamp(true), new LabelStamp('kept label'), new TagsStamp('kept')]));
        $row = $this->executions()[0] ?? [];
        $encoded = Normalizer::encode($row['payload'] ?? null);
        self::assertNotNull($encoded);
        self::assertLessThanOrEqual(200, \strlen($encoded));
        self::assertStringContainsString(Normalizer::TRUNCATED, $encoded, 'cut visibly marked');
        self::assertSame(['kept label', ['kept'], 'handled'], [$row['label'] ?? null, $row['tags'] ?? null, $row['outcome'] ?? null], 'the rest of the execution stays complete');
    }

    public function testBigintValuesBeyondTheFormerIntRangeAreStoredExactly(): void
    {
        $this->bootApp();
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        $record = new ExecutionRecord(Uuid::v7(), Uuid::v7(), 2_147_483_647, 'App\\Message', ExecutionMode::Async, Outcome::Handled, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), runMs: 3_000_000_000, waitMs: 9_000_000_000, memoryPeak: 5_000_000_000);
        self::assertSame(RecordResult::Inserted, $recorder->record($record));
        $row = $this->executions()[0] ?? [];
        self::assertSame(['3000000000', '9000000000', '5000000000', '2147483647'], [(string) self::s($row, 'run_ms'), (string) self::s($row, 'wait_ms'), (string) self::s($row, 'memory_peak'), (string) self::s($row, 'attempt')]);
    }
}
