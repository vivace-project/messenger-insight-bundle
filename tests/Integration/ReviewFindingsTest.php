<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\DBAL\Types\Types;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ChainStamp;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;

/**
 * Reproductions of the confirmed findings, kept as regression tests.
 *  - (P1): Insight stamps nested in the native ChainStamp / DispatchOnFailureStamp crossed none and the transport
 *    redaction;
 *  - (P1): a transport row whose headers are no array crashed the worker (TypeError, fail-open breach);
 *  - (P2): a send with RedeliveryStamp to a target behind an outbox (redispatch) kept a stale queue time;
 *  - (P2): the outbox of a transport turned a configured default "none" into "native";
 *  - (P2): an interop copy silently bypassed an application decorator of the InteropSerializer.
 */
final class ReviewFindingsTest extends InsightTestCase
{
    public function testR1NestedInsightStampsNeverCrossANoneBoundary(): void
    {
        $this->app(['pol_none' => ['stamp_mode' => 'none']], ['pol_none' => ['dsn' => self::dsn('pol_none')]], ['pol_none']);
        $next = new Envelope(new PolicyMessage('c2'), [new LabelStamp('Rechnung SECRET-max'), new TagsStamp('kunde-42'), new CapturePayloadStamp(true)]);
        $onFailure = new Envelope(new PolicyMessage('c3'), [new LabelStamp('failure SECRET-x')]);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('c1'), [new ChainStamp($next), new DispatchOnFailureStamp($onFailure)]));
        $row = $this->stored('pol_none');
        self::assertStringContainsString('ChainStamp', $row, 'the native stamps stay');
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $row, 'no nested Insight stamp crosses none');
        self::assertStringNotContainsString('SECRET', $row);
    }

    /**
     * The native chain semantics stay after the rebuild of the nested envelopes at a none boundary.
     */
    public function testT142TheNativeChainContinuesAfterANoneBoundary(): void
    {
        $this->app(['pol_none' => ['stamp_mode' => 'none']], ['pol_none' => ['dsn' => self::dsn('pol_none')]], ['pol_none']);
        $third = new Envelope(new PolicyMessage('ch3'), [new LabelStamp('third SECRET-c')]);
        $second = new Envelope(new PolicyMessage('ch2'), [new LabelStamp('second SECRET-b'), new ChainStamp($third)]);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('ch1'), [new ChainStamp($second)]));
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $this->stored('pol_none'));
        $this->consume(['pol_none'], 3);
        $rows = $this->executions();
        self::assertSame(['handled', 'handled', 'handled'], self::col($rows, 'outcome'), 'the native ChainMiddleware dispatched both follow-up messages');
        self::assertSame([null, null, null], self::col($rows, 'label'), 'nothing Insight-owned crossed the boundary');
    }

    public function testR1NestedLabelsAndTagsAreRedactedBeforeANativeSend(): void
    {
        $this->app([], ['pol_native' => ['dsn' => self::dsn('pol_native')]], ['pol_native']);
        $next = new Envelope(new PolicyMessage('c2'), [new LabelStamp('Rechnung SECRET-max'), new TagsStamp('billing', 'retry:manual')]);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('c1'), [new ChainStamp($next)]));
        $row = $this->stored('pol_native');
        self::assertStringContainsString('Rechnung ***', $row, 'nested label redacted');
        self::assertStringNotContainsString('SECRET-max', $row);
        self::assertStringNotContainsString('retry:manual', $row, 'nested reserved business tag removed');
    }

    public function testR2HeadersThatAreNoArrayNeverCrashTheWorker(): void
    {
        $this->app(['pol_none' => ['stamp_mode' => 'none'], 'pol_interop' => ['stamp_mode' => 'interop']], [
            'pol_none' => ['dsn' => self::dsn('pol_none'), 'retry_strategy' => ['max_retries' => 0]],
            'pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer', 'retry_strategy' => ['max_retries' => 0]],
        ], ['pol_none']);
        foreach (['pol_none', 'pol_interop'] as $queue) {
            $now = new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC'));
            $this->businessConnection()->insert('messenger_messages', ['body' => 'garbage', 'headers' => '"not an array"', 'queue_name' => $queue, 'created_at' => $now, 'available_at' => $now, 'delivered_at' => null], ['created_at' => Types::DATETIME_IMMUTABLE, 'available_at' => Types::DATETIME_IMMUTABLE]);
            $this->consume([$queue]); // natively a decoding failure (failure transport), never an uncaught TypeError
        }
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name IN ('pol_none', 'pol_interop')"), 'both damaged rows were handled natively');
    }

    public function testR4ASendWithRedeliveryStampToAnOutboxTargetGetsANewQueueTime(): void
    {
        $this->app([], [
            'pol_target' => ['dsn' => self::dsn('pol_target'), 'outbox' => self::dsn('pol_outbox')],
        ], ['pol_target']);
        $stale = (int) floor(microtime(true) * 1000) - 3_600_000;
        // a redispatch (e.g. messenger:failed:retry with redispatch) keeps the RedeliveryStamp: the OutboxSender sends it
        // directly into the target transport
        $this->bus()->dispatch(new Envelope(new PolicyMessage('r4'), [new RedeliveryStamp(0), new EnqueueStamp($stale)]));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_outbox'"));
        $this->consume(['pol_target']);
        $row = $this->executions()[0];
        self::assertLessThan(60_000, (int) self::s($row, 'wait_ms'), 'the queue time is the redispatch, not a stale earlier send');
    }

    public function testR5TheOutboxOfANativeTargetKeepsAConfiguredDefaultNone(): void
    {
        $this->bootApp([
            'messenger' => ['transports' => ['pol_target' => ['dsn' => self::dsn('pol_target'), 'outbox' => self::dsn('pol_outbox')]], 'routing' => [PolicyMessage::class => ['pol_target']]],
            'insight' => ['transports' => ['stamp_mode' => 'none', 'overrides' => ['pol_target' => ['stamp_mode' => 'native']]]],
        ]);
        \assert(null !== $this->kernel);
        $effective = $this->kernel->getContainer()->getParameter('vivace_messenger_insight.transports.effective');
        self::assertIsArray($effective);
        self::assertIsArray($effective['pol_target.outbox'] ?? null);
        self::assertSame('none', $effective['pol_target.outbox']['stamp_mode'] ?? null, 'the policy of the transport actually used: the configured default');
    }

    public function testR6AnInteropSerializerWithAnApplicationDecoratorIsRejected(): void
    {
        $this->expectExceptionMessageMatches('/decorated or configured beyond its constructor arguments/');
        $this->bootApp([
            'messenger' => ['transports' => ['pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer']], 'routing' => [PolicyMessage::class => ['pol_interop']]],
            'insight' => ['transports' => ['overrides' => ['pol_interop' => ['stamp_mode' => 'interop']]]],
            'interop_decorator' => true,
        ]);
    }

    /**
     * @param array<string, array<string, mixed>>        $overrides
     * @param array<string, array<string, mixed>|string> $transports
     * @param list<string>                               $routing
     */
    private function app(array $overrides, array $transports, array $routing): void
    {
        $this->bootApp([
            'messenger' => ['transports' => $transports, 'routing' => [PolicyMessage::class => $routing]],
            'insight' => ['transports' => ['overrides' => $overrides]],
        ]);
    }

    private static function dsn(string $queue): string
    {
        return 'doctrine://default?queue_name='.$queue.'&auto_setup=true';
    }

    private function stored(string $queue): string
    {
        $row = $this->businessConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ? ORDER BY id DESC', [$queue]);
        self::assertIsArray($row);

        return stripslashes((string) self::s($row, 'body'))."\n".(string) self::s($row, 'headers');
    }
}
