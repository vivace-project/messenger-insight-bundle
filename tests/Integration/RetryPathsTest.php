<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\MessageActions;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;

/**
 * Queue time of the retry paths compared. A message waits 5 s in the
 * failure transport; the queue time of the reused target transport begins with the actual resend, the dwell time in
 * the failure transport is never shown as its queue latency; unobservable times stay unknown (null). Native CLI paths
 * stay unchanged and create no Insight audit entry and no retry:manual tag.
 *
 * Proves [test-plan/TM-45, TM-46]
 */
final class RetryPathsTest extends InsightTestCase
{
    private const string TRACE = '0190a8d6-3333-7000-8000-000000000003';
    private const int DWELL_MS = 5000;

    public function testNativeRedispatchAndNativeStandardRetry(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]], 'messenger' => ['routing' => [ActionMessage::class => 'async']]]);
        $first = $this->failedMessage('n-1');
        $this->failedRetry([$first, '--force' => true, '--redispatch' => true]);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'async'"), 'native redispatch into the current routing');
        $this->consume(['async']);
        $rows = $this->executions();
        self::assertCount(1, $rows);
        self::assertLessThan(self::DWELL_MS - 1000, (int) self::i($rows[0], 'queue_latency_ms'), 'native --redispatch: queued from the redispatch');
        self::assertNotContains('retry:manual', self::a($rows[0], 'tags'), 'no reliable proof of a manual origin');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM messenger_audit'), 'native CLI: no artificial Insight audit');
        $second = $this->failedMessage('n-2');
        $this->failedRetry([$second, '--force' => true]);
        $standard = $this->executions()[1] ?? self::fail('standard retry not journaled');
        self::assertNull($standard['queued_at'], 'native standard retry in the CLI process: queue time unknown (null)');
        self::assertNull($standard['queue_latency_ms']);
        self::assertSame('async', $standard['transport'], 'processing transport = native original receiver');
    }

    public function testInsightRetryOfAnOutboxTargetGoesDirectlyToTheTarget(): void
    {
        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false]],
            'messenger' => [
                'transports' => ['pol_target' => ['dsn' => 'doctrine://default?queue_name=pol_target&auto_setup=true', 'outbox' => 'doctrine://default?queue_name=pol_outbox&auto_setup=true']],
                'routing' => [ActionMessage::class => 'pol_target'],
            ],
        ]);
        $id = $this->failedMessage('o-1');
        $result = $this->actions()->retry('failed', $id, new ActionContext('admin', ActionSource::Backend));
        self::assertSame(ActionStatus::Success, $result->status, $result->reason);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_target'"), 'retried envelope (RedeliveryStamp) bypasses the outbox');
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'pol_outbox'"));
        $this->consume(['pol_target']);
        $row = $this->executions()[0] ?? self::fail('not journaled');
        self::assertLessThan(self::DWELL_MS - 1000, (int) self::i($row, 'queue_latency_ms'), 'queued from the resend into the target');
        self::assertContains('retry:manual', self::a($row, 'tags'));
    }

    public function testInsightRetryIntoAStrictNoneTransport(): void
    {
        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false], 'transports' => ['overrides' => ['pol_none' => ['stamp_mode' => 'none']]]],
            'messenger' => [
                'transports' => ['pol_none' => 'doctrine://default?queue_name=pol_none&auto_setup=true'],
                'routing' => [ActionMessage::class => 'pol_none'],
            ],
        ]);
        $id = $this->failedMessage('x-1');
        self::assertSame(ActionStatus::Success, $this->actions()->retry('failed', $id, new ActionContext('admin', ActionSource::Backend))->status);
        $stored = self::scalarText($this->businessConnection()->fetchOne("SELECT headers FROM messenger_messages WHERE queue_name = 'pol_none'")).self::scalarText($this->businessConnection()->fetchOne("SELECT body FROM messenger_messages WHERE queue_name = 'pol_none'"));
        self::assertStringNotContainsString('ManualRetryStamp', $stored, 'the target policy still applies: strict none');
        self::assertStringNotContainsString('EnqueueStamp', $stored);
        $this->consume(['pol_none']);
        $row = $this->executions()[0] ?? self::fail('not journaled');
        self::assertNull($row['queued_at'], 'not observable behind a none boundary: unknown');
        self::assertNotContains('retry:manual', self::a($row, 'tags'), 'no manual origin across none');
        self::assertNotSame(self::TRACE, $row['trace_id'], 'documented trace break under none');
    }

    /**
     * @param array<string, mixed>|list<string> $arguments
     */
    private function failedRetry(array $arguments): void
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $input = [];
        $ids = [];
        foreach ($arguments as $key => $value) {
            if (\is_int($key)) {
                $ids[] = $value;
            } else {
                $input[$key] = $value;
            }
        }
        $input['id'] = $ids;
        (new CommandTester($application->find('messenger:failed:retry')))->execute($input, ['interactive' => false]);
    }

    private function failedMessage(string $id): string
    {
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failedAt = (int) floor(microtime(true) * 1000) - self::DWELL_MS;
        $failed->send(new Envelope(new ActionMessage($id), [
            new BusNameStamp('messenger.bus.default'),
            new TraceStamp(self::TRACE, $failedAt - 1000),
            new AttemptStamp(1),
            new EnqueueStamp($failedAt), // begin of the send into the failure transport
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
        ]));

        return self::scalarText($this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'"));
    }

    private function actions(): MessageActions
    {
        $actions = $this->service('mi_test.message_actions');
        \assert($actions instanceof MessageActions);

        return $actions;
    }
}
