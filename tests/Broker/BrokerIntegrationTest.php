<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Broker;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\MessageActions;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Transport\Capability;
use Vivace\MessengerInsightBundle\Transport\CountState;
use Vivace\MessengerInsightBundle\Transport\QueueInspector;

/**
 * Real Redis and RabbitMQ evidence of the Insight integration points,
 * deliberately few and representative (only the own integration points, no repetition per transport): capability
 * detection, count/list/find states, an Insight retry and remove through the broker, the Redis remove decision
 * (delete_after_reject), AMQP without remove and with confirmed sends only, real AMQP header types; a manual
 * scheduler trigger into Redis and confirmed AMQP with the optional run id header, the native scheduler redispatch into
 * both brokers. The native broker
 * behavior itself is assumed. Testsuite "broker" (not part of the default run): requires MI_TEST_REDIS_DSN and
 * MI_TEST_AMQP_DSN to disposable services (see CONTRIBUTING.md); missing infrastructure fails instead of skipping.
 *
 * Proves [test-plan/TM-26, TM-40, TM-58]
 */
final class BrokerIntegrationTest extends InsightTestCase
{
    private string $redis = '';
    private string $amqp = '';
    private string $suffix = '';

    protected function setUp(): void
    {
        $redis = getenv('MI_TEST_REDIS_DSN');
        $amqp = getenv('MI_TEST_AMQP_DSN');
        if (!\is_string($redis) || '' === $redis || !\is_string($amqp) || '' === $amqp) {
            self::fail('Testsuite "broker" requires MI_TEST_REDIS_DSN and MI_TEST_AMQP_DSN (see CONTRIBUTING.md); BLOCKED without infrastructure.');
        }
        $this->redis = $redis;
        $this->amqp = $amqp;
        $this->suffix = bin2hex(random_bytes(4));
    }

    public function testRedisCapabilitiesStatesRetryAndRemove(): void
    {
        $this->app([
            'rd_target' => ['dsn' => $this->stream('target'), 'retry_strategy' => ['max_retries' => 0], 'failure_transport' => 'rd_failed'],
            'rd_failed' => $this->stream('failed'),
            'rd_keep' => $this->stream('keep').'?delete_after_reject=false',
        ], 'rd_target');
        $this->bus()->dispatch(new ActionMessage('redis-1', fail: true));
        $this->consume(['rd_target']); // fails, forwarded natively to the Redis failure transport
        $info = $this->inspector()->transport('rd_failed');
        self::assertNotNull($info);
        self::assertSame(['RedisTransport', 'redis', 'redis_group_lag'], [$info->class, $info->idFormat, $info->countSemantics]);
        self::assertTrue($info->retry->isSupported(), 'listable Redis failure transport with delete_after_ack');
        self::assertTrue($info->remove->isSupported(), 'delete_after_reject: the reject removes the stream entry');
        self::assertSame('redis_delete_after_reject_disabled', $this->inspector()->transport('rd_keep')?->remove->reason, 'without deletion the entry would stay listed: no remove');
        $count = $this->inspector()->count('rd_failed');
        self::assertSame(CountState::Ok, $count->state);
        $listing = $this->inspector()->list('rd_failed', 10);
        self::assertCount(1, $listing->messages);
        $id = $listing->messages[0]->id;
        self::assertMatchesRegularExpression('/^\d+-\d+$/', $id, 'native stream id');
        self::assertSame('rd_target', $listing->messages[0]->originalTransport);
        self::assertSame($id, $this->inspector()->find('rd_failed', $id)?->id);
        $retry = $this->actions()->retry('rd_failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $retry->status, $retry->reason);
        self::assertSame([], $this->inspector()->list('rd_failed', 10)->messages, 'ack removed the original from the stream');
        $this->consume(['rd_target']);
        $manual = array_values(array_filter($this->executions(), static fn (array $r): bool => \in_array('retry:manual', self::a($r, 'tags'), true)));
        self::assertCount(1, $manual, 'the copy was processed through Redis and marked');
        // remove: the message is in the failure transport again
        $id = $this->inspector()->list('rd_failed', 10)->messages[0]->id ?? self::fail('no failure message');
        $removed = $this->actions()->remove('rd_failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $removed->status, $removed->reason);
        self::assertSame([], $this->inspector()->list('rd_failed', 10)->messages, 'confirmed by a renewed read');
        // an entry delivered to a consumer and not acknowledged (in processing) is never removed
        $this->bus()->dispatch(new ActionMessage('redis-2', fail: true));
        $this->consume(['rd_target']);
        $failedTransport = $this->service('messenger.transport.rd_failed');
        \assert($failedTransport instanceof \Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface);
        self::assertCount(1, [...$failedTransport->get()], 'delivered to a consumer of the group (XREADGROUP), not acknowledged');
        $id = $this->inspector()->list('rd_failed', 10)->messages[0]->id ?? self::fail('no failure message');
        self::assertSame('in_delivery', $this->actions()->remove('rd_failed', $id, $this->context())->reason);
        self::assertSame('in_delivery', $this->actions()->retry('rd_failed', $id, $this->context())->reason);
        self::assertCount(1, $this->inspector()->list('rd_failed', 10)->messages, 'nothing changed');
    }

    public function testAmqpCapabilitiesAndOnlyConfirmedSendsAsRetryTarget(): void
    {
        $this->app([
            'amqp_conf' => ['dsn' => $this->amqp, 'options' => $this->amqpOptions('conf') + ['confirm_timeout' => 2]],
            'amqp_plain' => ['dsn' => $this->amqp, 'options' => $this->amqpOptions('plain')],
        ], 'amqp_plain');
        $info = $this->inspector()->transport('amqp_conf');
        self::assertNotNull($info);
        self::assertSame(['AmqpTransport', 'amqp_ready'], [$info->class, $info->countSemantics]);
        self::assertTrue($info->count->isSupported());
        self::assertSame([Capability::UNSUPPORTED, 'not_listable'], [$info->list->state, $info->list->reason], 'AMQP is not generically listable');
        self::assertSame('amqp_no_remove_by_id', $info->remove->reason);
        $id = $this->failedMessage('amqp-1');
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame('unconfirmed_sender', $refused->reason, 'without publisher confirms the send is not a confirmed persistence');
        self::assertNull($refused->auditStatus);

        $this->app([
            'amqp_conf' => ['dsn' => $this->amqp, 'options' => $this->amqpOptions('conf') + ['confirm_timeout' => 2]],
        ], 'amqp_conf');
        $id = $this->failedMessage('amqp-2');
        $retry = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $retry->status, $retry->reason);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && 1 !== $this->inspector()->count('amqp_conf')->count) {
            usleep(200_000);
        }
        self::assertSame(1, $this->inspector()->count('amqp_conf')->count, 'broker count of the ready copy');
        $this->consume(['amqp_conf']);
        self::assertContains('retry:manual', self::a($this->executions()[0] ?? self::fail('not processed'), 'tags'));
    }

    public function testAmqpIntegerAndStringInteropHeaders(): void
    {
        $this->app(['amqp_iop' => ['dsn' => $this->amqp, 'serializer' => 'messenger.transport.interop_serializer', 'options' => $this->amqpOptions('iop')]], 'amqp_iop', ['transports' => ['overrides' => ['amqp_iop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true]]]]], PolicyMessage::class);
        $this->consume(['amqp_iop'], 1, 2); // declares exchange and queue (auto_setup)
        $trace = Uuid::v7()->toRfc4122();
        $parts = parse_url($this->amqp);
        \assert(\is_array($parts));
        $connection = new \AMQPConnection(['host' => $parts['host'] ?? '', 'port' => $parts['port'] ?? 5672, 'login' => urldecode($parts['user'] ?? ''), 'password' => urldecode($parts['pass'] ?? '')]);
        $connection->connect();
        $exchange = new \AMQPExchange(new \AMQPChannel($connection));
        $exchange->setName('mi_test_x_iop_'.$this->suffix);
        // a foreign producer: AMQP field table types as sent, x-insight-attempt as integer
        $exchange->publish('{"id":"amqp-iop","failTimes":0,"dispatchChild":false,"sleepMs":0,"writeBusinessRow":false}', null, \AMQP_NOPARAM, [
            'content_type' => 'application/json',
            'headers' => ['type' => PolicyMessage::class, 'Content-Type' => 'application/json', 'x-insight-trace-id' => $trace, 'x-insight-attempt' => 4],
        ]);
        $connection->disconnect();
        $this->consume(['amqp_iop']);
        $row = $this->executions()[0] ?? self::fail('foreign message not processed');
        self::assertSame([$trace, '5'], [self::s($row, 'trace_id'), self::s($row, 'attempt')], 'integer header imported: previous attempt 4');
        // own export and import through the broker (string header values)
        $this->bus()->dispatch(new Envelope(new PolicyMessage('amqp-own'), [new TraceStamp($trace, null), new AttemptStamp(7)]));
        $this->consume(['amqp_iop']);
        $own = $this->executions()[1] ?? self::fail('own message not processed');
        self::assertSame([$trace, '8'], [self::s($own, 'trace_id'), self::s($own, 'attempt')]);
    }

    public function testManualSchedulerTriggerIntoRedisAndConfirmedAmqpWithTheRunIdHeader(): void
    {
        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false], 'scheduler' => ['trigger' => ['allow_transport_override' => true, 'allowed_transports' => ['rd_sched', 'amqp_sched', 'amqp_plain']]], 'transports' => ['overrides' => ['amqp_sched' => ['stamp_mode' => 'interop', 'interop' => ['export_schedule_run_id' => true, 'accept_headers' => true]]]]],
            'messenger' => ['transports' => [
                'rd_sched' => ['dsn' => $this->stream('sched'), 'retry_strategy' => ['max_retries' => 0]],
                'amqp_sched' => ['dsn' => $this->amqp, 'serializer' => 'messenger.transport.interop_serializer', 'options' => $this->amqpOptions('sched') + ['confirm_timeout' => 2]],
                'amqp_plain' => ['dsn' => $this->amqp, 'options' => $this->amqpOptions('splain')],
            ]],
        ]);
        $trigger = $this->service('mi_test.scheduler.task_trigger');
        \assert($trigger instanceof \Vivace\MessengerInsightBundle\Scheduling\TaskTrigger);
        $redis = $trigger->trigger('mi_trigger', 'one', $this->context(), 'rd_sched');
        self::assertSame('success', $redis->status->value, $redis->reason);
        $this->consume(['rd_sched']);
        $row = $this->executions()[0] ?? self::fail('triggered message not processed');
        self::assertSame([$redis->details['run_id'] ?? null, 1], [self::s($row, 'schedule_run_id'), self::i($row, 'schedule_manual')], 'run over Redis');
        self::assertSame('unconfirmed_sender', $trigger->trigger('mi_trigger', 'one', $this->context(), 'amqp_plain')->reason, 'AMQP only with publisher confirms');
        $this->consume(['amqp_sched'], 1, 2); // declares exchange and queue (auto_setup)
        $amqp = $trigger->trigger('mi_trigger', 'one', $this->context(), 'amqp_sched');
        self::assertSame('success', $amqp->status->value, $amqp->reason);
        $parts = parse_url($this->amqp);
        \assert(\is_array($parts));
        $connection = new \AMQPConnection(['host' => $parts['host'] ?? '', 'port' => $parts['port'] ?? 5672, 'login' => urldecode($parts['user'] ?? ''), 'password' => urldecode($parts['pass'] ?? '')]);
        $connection->connect();
        $queue = new \AMQPQueue(new \AMQPChannel($connection));
        $queue->setName('mi_test_q_sched_'.$this->suffix);
        $raw = null;
        for ($i = 0; $i < 20 && !$raw instanceof \AMQPEnvelope; ++$i) {
            $raw = $queue->get();
            usleep(100_000);
        }
        self::assertInstanceOf(\AMQPEnvelope::class, $raw);
        $headers = $raw->getHeaders();
        self::assertSame($amqp->details['run_id'] ?? null, $headers['x-insight-schedule-run-id'] ?? null, 'only the run id as external correlation');
        self::assertSame([], array_values(array_filter(array_keys($headers), static fn (string $h): bool => str_contains($h, 'schedule') && 'x-insight-schedule-run-id' !== $h)), 'no schedule or task names');
        $tag = $raw->getDeliveryTag();
        self::assertIsInt($tag, 'a fetched message carries its delivery tag');
        // the same body and headers from a producer outside this process (a requeued delivery would be rejected
        // natively as redelivered before any handler, without an execution)
        $queue->ack($tag);
        $exchange = new \AMQPExchange(new \AMQPChannel($connection));
        $exchange->setName('mi_test_x_sched_'.$this->suffix);
        $exchange->publish($raw->getBody(), null, \AMQP_NOPARAM, ['content_type' => $raw->getContentType(), 'headers' => $headers]);
        $connection->disconnect();
        $this->consume(['amqp_sched']);
        $copy = $this->executions()[1] ?? self::fail('interop message not processed');
        self::assertSame($headers['x-insight-trace-id'] ?? null, $copy['trace_id'], 'accepted headers are imported (trace) ...');
        self::assertNull($copy['schedule_run_id'], '... the run id never: no local scheduler assignment from a foreign run id');
    }

    public function testNativeSchedulerRedispatchIntoRedisAndAmqp(): void
    {
        foreach (['rd_relay' => ['dsn' => $this->stream('relay'), 'retry_strategy' => ['max_retries' => 0]], 'amqp_relay' => ['dsn' => $this->amqp, 'options' => $this->amqpOptions('relay') + ['confirm_timeout' => 2]]] as $name => $transport) {
            $this->bootApp(['insight' => ['workers' => ['enabled' => false]], 'messenger' => ['transports' => [$name => $transport]], 'relay_transport' => $name]);
            $this->consume([$name], 1, 1); // auto setup
            $this->consume(['scheduler_mi_run'], 50, 3);
            $this->consume([$name], 20, 3);
            $copies = array_values(array_filter($this->executions(), static fn (array $r): bool => $name === $r['transport']));
            self::assertNotEmpty($copies, $name.': redispatched copies processed');
            self::assertSame(['relay', 1], [$copies[0]['schedule_task_id'], self::i($copies[0], 'attempt')], $name);
            self::assertNotNull($copies[0]['schedule_run_id'], $name.': run over the broker');
            self::assertNotNull($copies[0]['queued_at'], $name.': enqueue time of the redispatch');
        }
    }

    /**
     * @param array<string, array<string, mixed>|string> $transports
     * @param array<string, mixed>                       $insight
     */
    private function app(array $transports, string $route, array $insight = [], string $message = ActionMessage::class): void
    {
        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false]] + $insight,
            'messenger' => ['transports' => $transports, 'routing' => [$message => $route]],
        ]);
    }

    private function stream(string $name): string
    {
        return rtrim($this->redis, '/').'/mi_test_'.$name.'_'.$this->suffix.'/mi_test_group/mi_test_consumer';
    }

    /**
     * @return array<string, mixed>
     */
    private function amqpOptions(string $name): array
    {
        return ['exchange' => ['name' => 'mi_test_x_'.$name.'_'.$this->suffix], 'queues' => ['mi_test_q_'.$name.'_'.$this->suffix => []]];
    }

    private function failedMessage(string $id): string
    {
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->send(new Envelope(new ActionMessage($id), [new BusNameStamp('messenger.bus.default'), new SentToFailureTransportStamp('async'), new RedeliveryStamp(0)]));

        return self::scalarText($this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'"));
    }

    private function inspector(): QueueInspector
    {
        $inspector = $this->service('mi_test.queue_inspector');
        \assert($inspector instanceof QueueInspector);

        return $inspector;
    }

    private function actions(): MessageActions
    {
        $actions = $this->service('mi_test.message_actions');
        \assert($actions instanceof MessageActions);

        return $actions;
    }

    private function context(): ActionContext
    {
        return new ActionContext('broker-test', ActionSource::Cli);
    }
}
