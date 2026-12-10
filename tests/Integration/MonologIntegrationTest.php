<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Monolog\Handler\TestHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\SyncMessage;

/**
 * Optional MonologBundle integration in an isolated test application variant. With
 * MonologBundle the Insight diagnostics use the logger channel "messenger_insight"; the application's other channels
 * and its logger configuration stay unchanged; diagnostics are throttled, contain no captured values (no label, payload
 * or SQL parameter markers) and a failing handler never changes the business outcome. Without MonologBundle the
 * application's PSR-3 "logger" service is used as it is (covered by JournalFailureTest/AuditFindingsTest).
 */
final class MonologIntegrationTest extends InsightTestCase
{
    public function testInsightDiagnosticsUseTheMessengerInsightChannel(): void
    {
        $this->bootApp(['monolog' => true]);
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        for ($i = 1; $i <= 5; ++$i) {
            $this->bus()->dispatch(new Envelope(new SyncMessage('monolog-'.$i), [new LabelStamp('SECRET-LABEL-MARKER-'.$i)]));
        }
        $appLogger = $this->service('logger');
        \assert($appLogger instanceof LoggerInterface);
        $appLogger->info('application message');
        $handler = $this->service('monolog.handler.main');
        \assert($handler instanceof TestHandler);
        $channels = [];
        $insight = [];
        foreach ($handler->getRecords() as $record) {
            $channels[$record->channel] = true;
            if (str_starts_with($record->message, 'Messenger Insight')) {
                $insight[] = $record;
            }
        }
        self::assertNotSame([], $insight, 'precondition: journal outage produced diagnostics');
        foreach ($insight as $record) {
            self::assertSame('messenger_insight', $record->channel, $record->message);
        }
        self::assertArrayHasKey('app', $channels, 'application channel unchanged');
        $recorder = $this->service('vivace_messenger_insight.journal.recorder');
        \assert($recorder instanceof ExecutionRecorder);
        self::assertSame(5, $recorder->journalDropped);
        self::assertLessThan(5 + 2, \count($insight), 'throttled: not one entry per drop plus transitions');
        $dump = (string) json_encode(array_map(static fn ($r): array => $r->toArray(), $handler->getRecords()));
        self::assertStringNotContainsString('SECRET-LABEL-MARKER', $dump, 'no captured values in diagnostics');
    }
}
