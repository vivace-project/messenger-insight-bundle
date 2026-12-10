<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\MessageActions;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditRepository;
use Vivace\MessengerInsightBundle\Event\AdministrativeActionCompletedEvent;
use Vivace\MessengerInsightBundle\Event\MessageRemovedEvent;
use Vivace\MessengerInsightBundle\Event\MessageRetriedEvent;
use Vivace\MessengerInsightBundle\Locking\InsightLocks;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\ManualRetryStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Handler\ActionHandler;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ActionEventProbe;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\ControllableLockStore;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\FailingMiddleware;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\TransportFaultConnection;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Transport\RecordingTransport;

/**
 * Administrative actions on real native Doctrine transports: audit-first, transactions, positive membership, canonical
 * ids, aliases and remove opt-in,
 * locks and lease loss, sender guard before the first send, retry, remove, batch, events. Every security rule with a
 * negative control.
 *
 * Proves [test-plan/TM-35, TM-36, TM-37, TM-38, TM-39, TM-45, TM-46, TM-108]
 */
final class MessageActionsTest extends InsightTestCase
{
    private const string TRACE = '0190a8d6-1111-7000-8000-000000000001';

    protected function tearDown(): void
    {
        RecordingTransport::reset();
        ControllableLockStore::reset();
        AuditFaultConnection::reset();
        TransportFaultConnection::reset();
        ActionEventProbe::reset();
        parent::tearDown();
    }

    public function testRetryRedispatchesThroughTheCurrentRoutingAndRemovesTheOriginalAfterTheConfirmedSend(): void
    {
        $this->boot();
        $id = $this->failedMessage('r-1', [new DelayStamp(60_000)]);
        $result = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $result->status, $result->reason);
        self::assertSame('redispatched', $result->reason);
        self::assertSame('success', $result->auditStatus);
        self::assertTrue($result->auditCompleted());
        self::assertFalse($result->duplicatePossible);
        self::assertSame(60_000, $result->details['historical_delay_removed_ms'] ?? null, 'historical delay removed');
        self::assertSame([], $this->queue('failed'), 'original removed after the confirmed send');
        $copies = $this->queue('async');
        self::assertCount(1, $copies, 'exactly one copy in the target of the current routing');
        $copy = $this->decode('async', $copies[0]);
        self::assertNull($copy->last(DelayStamp::class), 'the copy carries no historical delay');
        $manual = $copy->last(ManualRetryStamp::class);
        self::assertNotNull($manual);
        self::assertSame($result->actionId, $manual->actionId, 'action id of the actual action context');
        self::assertSame(4, $manual->attempt, 'marks the next attempt after the last valid one (3)');
        self::assertSame(3, $manual->retriedAttempt);
        self::assertSame(self::TRACE, $copy->last(TraceStamp::class)?->traceId, 'trace kept');
        self::assertNull($copy->last(SentToFailureTransportStamp::class), 'native redispatch preparation');
        $audit = $this->audits();
        self::assertCount(1, $audit);
        self::assertSame(['retry', 'backend', 'transport_message', 'failed#'.$id, 'success'], [$audit[0]['action'], $audit[0]['source'], $audit[0]['target_type'], $audit[0]['target_identifier'], $audit[0]['status']]);
        $details = json_decode((string) self::s($audit[0], 'details'), true);
        self::assertIsArray($details);
        $senders = \is_array($details['routing'] ?? null) && \is_array($details['routing']['senders'] ?? null) ? $details['routing']['senders'] : [];
        self::assertSame('async', \is_array($senders[0] ?? null) ? self::scalarText($senders[0]['alias'] ?? null) : null, 'routing assessment audited');
        self::assertStringNotContainsString('secret-123', (string) self::s($audit[0], 'details'), 'no error text, no payload in the audit');
        self::assertSame([], ActionHandler::handled($this->stateDir()), 'no handler in the administrative process');
        $entry = $this->repository()->find((string) $result->actionId);
        self::assertNotNull($entry);
        self::assertSame('success', $entry->getStatus());
    }

    public function testTheManualRetryIsMarkedOnlyForItsOwnAttemptAndQueuedFromTheResend(): void
    {
        $this->boot();
        $id = $this->failedMessage('r-2', [], fail: true, queuedAgoMs: 5000);
        $result = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $result->status, $result->reason);
        $this->consume(['async'], 2); // manual attempt 4 fails, automatic retry attempt 5
        $rows = array_values(array_filter($this->executions(), static fn (array $r): bool => 'async' === $r['execution_mode']));
        self::assertSame([4, 5], self::attempts($rows));
        self::assertContains('retry:manual', self::a($rows[0], 'tags'), 'exactly the manually triggered step');
        self::assertNotContains('retry:manual', self::a($rows[1], 'tags'), 'not the following automatic retry');
        self::assertSame(self::TRACE, $rows[0]['trace_id']);
        // the queue time begins with the actual resend, not with the 5 s in the failure transport
        self::assertLessThan(4000, (int) self::i($rows[0], 'queue_latency_ms'), 'failure transport dwell time is no queue latency of the target');
    }

    public function testTheAuditFirstRule(): void
    {
        // explicit journal connection with the fault-injecting wrapper class: the server database in server runs,
        // otherwise a separate SQLite file (same pattern as SyncTrackingTest)
        $server = getenv('MI_TEST_DATABASE_URL');
        $this->boot(extra: ['journal_url' => \is_string($server) && '' !== $server ? $server : 'sqlite:///%mi_test.state_dir%/journal.db', 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['insight_journal' => ['wrapper_class' => AuditFaultConnection::class]]]]]]);
        $id = $this->failedMessage('a-1');
        AuditFaultConnection::$failInsert = true;
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Failed, 'audit_unavailable', null], [$refused->status, $refused->reason, $refused->auditStatus]);
        self::assertCount(1, $this->queue('failed'), 'no mutation without the initial audit entry');
        self::assertSame([], $this->queue('async'), 'nothing sent');
        self::assertSame('audit_unavailable', $this->actions()->retryBatch('failed', [$id], $this->context())->reason, 'no batch operation without the batch audit entry');
        self::assertCount(1, $this->queue('failed'));
        AuditFaultConnection::$failInsert = false;
        $this->journalConnection()->beginTransaction();
        $refused = $this->actions()->remove('failed', $id, $this->context());
        $this->journalConnection()->rollBack();
        self::assertSame('audit_not_durable', $refused->reason, 'open transaction on the audit connection');
        self::assertCount(1, $this->queue('failed'));
        self::assertSame([], $this->audits());
        AuditFaultConnection::$failUpdate = true;
        $done = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $done->status, 'the known mutation outcome is reported');
        self::assertSame('pending', $done->auditStatus, 'audit completion failed: transparently pending');
        self::assertFalse($done->auditCompleted());
        self::assertCount(1, $this->queue('async'), 'no automatic repetition of the mutation');
        self::assertSame(['pending'], array_column($this->audits(), 'status'));
    }

    public function testABusinessRollbackDoesNotRemoveTheAuditAndOpenTransportTransactionsAreRefused(): void
    {
        $this->boot(extra: ['second_connection' => true], messenger: ['transports' => ['async_second' => ['dsn' => 'doctrine://second?queue_name=async_second&auto_setup=true']], 'routing' => [ActionMessage::class => 'async_second']]);
        $id = $this->failedMessage('t-1');
        $second = $this->service('doctrine.dbal.second_connection');
        \assert($second instanceof Connection);
        $target = $this->service('messenger.transport.async_second');
        \assert($target instanceof \Symfony\Component\Messenger\Transport\SetupableTransportInterface);
        $target->setup(); // portable table creation on the second connection (SQLite file or the same server database)
        $second->beginTransaction();
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame('target_transaction_open', $refused->reason, 'open uncontrolled transaction on the target connection');
        self::assertNull($refused->auditStatus);
        $second->rollBack();
        $default = $this->businessConnection();
        $default->beginTransaction();
        $default->beginTransaction(); // nested (savepoint)
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame('source_transaction_open', $refused->reason, 'nested transaction on the source connection');
        $default->rollBack();
        $default->rollBack();
        self::assertSame([], $this->audits(), 'refusals before the audit step create no entry');
        // a business transaction on an unrelated connection: the audit is independent and survives its rollback
        $second->beginTransaction();
        $second->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('x', '[]', 'unrelated', '2026-01-01', '2026-01-01')");
        $removed = $this->actions()->remove('failed', $id, $this->context());
        $second->rollBack();
        self::assertSame(ActionStatus::Success, $removed->status, $removed->reason);
        self::assertSame(['success'], array_column($this->audits(), 'status'), 'audit not removed by the business rollback');
    }

    public function testPositiveMembershipCanonicalIdsAndTheNegativeControl(): void
    {
        $this->boot();
        $failedId = $this->failedMessage('m-1');
        $this->bus()->dispatch(new ActionMessage('foreign')); // regular message in the async queue of the same table
        $foreignId = (string) self::s($this->queue('async')[0], 'id');
        $refused = $this->actions()->remove('failed', $foreignId, $this->context());
        self::assertSame(ActionStatus::NotFound, $refused->status, 'a foreign id of another queue in the same table is not found');
        self::assertCount(1, $this->queue('async'), 'and never mutated');
        self::assertSame('non_canonical_id', $this->actions()->retry('failed', '0'.$failedId, $this->context())->reason, 'alternative spelling refused, not normalized');
        self::assertSame('non_canonical_id', $this->actions()->remove('failed', $failedId.' ', $this->context())->reason);
        self::assertSame([], $this->audits());
        // negative control: the native receiver deletes by id without queue binding - a constructed envelope with the
        // foreign id removes the row of the other queue; exactly what the membership rule prevents
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->reject(new Envelope(new \stdClass(), [new DoctrineReceivedStamp($foreignId)]));
        self::assertSame([], $this->queue('async'), 'native reject without membership check deleted the foreign row');
    }

    public function testRemoveOptInAndAliasConflicts(): void
    {
        $this->boot(messenger: ['transports' => ['async_alias' => ['dsn' => 'doctrine://default?queue_name=async&auto_setup=true']]], insight: ['transports' => ['overrides' => ['async' => ['allow_remove' => true]]]]);
        $this->bus()->dispatch(new ActionMessage('regular'));
        $id = (string) self::s($this->queue('async')[0], 'id');
        self::assertSame('alias_conflict', $this->actions()->remove('async', $id, $this->context())->reason, 'opt-in on one alias, not on the other: disabled for both');
        self::assertSame('remove_not_enabled', $this->actions()->remove('async_alias', $id, $this->context())->reason, 'no bypass through the other alias');
        self::assertSame('remove_not_enabled', $this->actions()->capability('remove', 'async_b')->reason, 'regular remove is off by default');
        self::assertCount(1, $this->queue('async'));

        $this->boot(messenger: ['transports' => ['async_alias' => ['dsn' => 'doctrine://default?queue_name=async&auto_setup=true']]], insight: ['transports' => ['allow_remove' => true]]);
        $this->bus()->dispatch(new ActionMessage('regular'));
        $id = (string) self::s($this->queue('async')[0], 'id');
        $removed = $this->actions()->remove('async_alias', $id, $this->context());
        self::assertSame(ActionStatus::Success, $removed->status, $removed->reason);
        self::assertSame('not_interrupted', $removed->details['running_handler'] ?? null, 'a running handler is not stopped');
        self::assertSame([], $this->queue('async'));
    }

    public function testDeclaredAliasGroupsWithContradictoryRemoveOptInsAreRejected(): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage('allow remove differently');
        $this->boot(insight: ['transports' => ['alias_groups' => [['async', 'async_b']], 'overrides' => ['async' => ['allow_remove' => true]]]]);
    }

    public function testSendersAreSecuredBeforeTheFirstSend(): void
    {
        $this->boot(messenger: ['routing' => [ActionMessage::class => ['async', 'sync']]]);
        $id = $this->failedMessage('s-1');
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame('sync_sender', $refused->reason, 'routing pre-check: a synchronous sender is refused');
        self::assertNull($refused->auditStatus);
        self::assertSame([], $this->queue('async'), 'not even the asynchronous copy was sent');

        // dynamically added sender after the pre-check: the guard sees the actual list before the first send
        $this->boot(messenger: ['routing' => [ActionMessage::class => 'async']], extra: ['dynamic_senders' => 'sync']);
        $id = $this->failedMessage('s-2');
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Failed, 'sender_rejected'], [$refused->status, $refused->reason]);
        self::assertSame('sync_sender', $refused->details['rejected'] ?? null);
        self::assertSame([], $this->queue('async'), 'the first (asynchronous) sender was not used either');
        self::assertCount(1, $this->queue('failed'), 'original stays');
        self::assertSame(['failed'], array_column($this->audits(), 'status'), 'audited as failed without mutation');
        self::assertSame([], ActionHandler::handled($this->stateDir()), 'no handler ran');
    }

    public function testNonPersistentUnclassifiedAndDeclaredSenders(): void
    {
        $this->boot(messenger: ['transports' => ['recording' => ['dsn' => 'mi-recording://recording']], 'routing' => [ActionMessage::class => 'bench']]);
        $id = $this->failedMessage('n-1');
        self::assertSame('non_persistent_sender', $this->actions()->retry('failed', $id, $this->context())->reason, 'in-memory copy would only live in this process');
        $this->boot(messenger: ['transports' => ['recording' => ['dsn' => 'mi-recording://recording']], 'routing' => [ActionMessage::class => 'recording']]);
        $id = $this->failedMessage('n-2');
        self::assertSame('unclassified_sender', $this->actions()->retry('failed', $id, $this->context())->reason);
        self::assertSame([], RecordingTransport::sentTo('recording'));
        $this->boot(messenger: ['transports' => ['recording' => ['dsn' => 'mi-recording://recording']], 'routing' => [ActionMessage::class => 'recording']], insight: ['transports' => ['retry_declared_async_transports' => ['recording']]]);
        $id = $this->failedMessage('n-3');
        $done = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame(ActionStatus::Success, $done->status, 'explicit application release');
        self::assertCount(1, RecordingTransport::sentTo('recording'));
        RecordingTransport::$fail['recording'] = true;
        $calls = 0;
        RecordingTransport::$hook['recording'] = static function (Envelope $envelope) use (&$calls): void {
            if (++$calls > 1) {
                RecordingTransport::$fail['recording'] = false; // a repetition would succeed
            }
        };
        $id = $this->failedMessage('n-4');
        $unknown = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Unknown, 'dispatch_unconfirmed', true], [$unknown->status, $unknown->reason, $unknown->duplicatePossible], 'unconfirmed send: original stays');
        self::assertSame(1, $calls, 'an ambiguous outcome is never repeated automatically');
        self::assertCount(1, $this->queue('failed'));
        self::assertSame('unknown', $unknown->auditStatus);
    }

    public function testNoSenderAndUndecodableMessages(): void
    {
        $this->boot(messenger: ['routing' => [\stdClass::class => 'async']]); // ActionMessage not routed: no sender
        $id = $this->failedMessage('u-1');
        self::assertSame('no_sender', $this->actions()->retry('failed', $id, $this->context())->reason, 'would be handled in the administrative process');
        self::assertSame([], ActionHandler::handled($this->stateDir()));
        $this->businessConnection()->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('not php', '{\"type\":\"Unknown\\\\\\\\Gone\"}', 'failed', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $broken = self::scalarText($this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'"));
        self::assertSame('undecodable', $this->actions()->retry('failed', $broken, $this->context())->reason, 'no guessed class, no retry');
        $removed = $this->actions()->remove('failed', $broken, $this->context());
        self::assertSame(ActionStatus::Success, $removed->status, 'an undecodable failure message stays removable');
    }

    public function testLockExclusionAndUnavailableLockStore(): void
    {
        $this->boot();
        $id = $this->failedMessage('l-1');
        $locks = $this->service('mi_test.locks');
        \assert($locks instanceof InsightLocks);
        $held = $locks->acquire('action.'.$id, 0.5);
        self::assertNotNull($held);
        $start = hrtime(true);
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame('lock_timeout', $refused->reason, 'a concurrent Insight action holds the canonical id');
        self::assertGreaterThanOrEqual(1_900_000_000, hrtime(true) - $start, 'acquisition budget of a single action: 2 s');
        $locks->release($held);
        self::assertSame([], $this->audits());
        $this->boot(insight: ['locking' => ['store' => 'missing']]);
        self::assertSame('lock_store_unavailable', $this->actions()->capability('retry', 'failed')->reason, 'no protected action without lock store');

        // a configured lock store failing at the acquisition: no unprotected action, no audit; a batch stops (systemic)
        $this->boot(insight: ['locking' => ['store' => 'mi_test', 'lease' => 10.0], 'journal' => ['timeouts' => ['connect' => 1, 'read' => 2]], 'transports' => ['overrides' => ['failed' => ['operation_timeout' => 2.0], 'async' => ['operation_timeout' => 2.0]]]], extra: ['controllable_lock' => true]);
        $ids = [$this->failedMessage('l-2'), $this->failedMessage('l-3')];
        ControllableLockStore::$failSave = true;
        $single = $this->actions()->retry('failed', $ids[0], $this->context());
        self::assertSame([ActionStatus::Failed, 'lock_unavailable', null], [$single->status, $single->reason, $single->auditStatus]);
        $batch = $this->actions()->retryBatch('failed', $ids, $this->context());
        self::assertSame('systemic_failure', $batch->aborted);
        self::assertSame([ActionStatus::Failed, ActionStatus::NotProcessed], array_map(static fn ($item): ActionStatus => $item->result->status, $batch->items));
        self::assertCount(2, $this->queue('failed'), 'nothing mutated');
        self::assertSame([], $this->queue('async'));
        self::assertSame(['failed'], array_column($this->audits(), 'status'), 'only the batch entry, completed as failed');
    }

    public function testLeaseLossBeforeAndAfterTheSendWithAnExpiringStore(): void
    {
        $insight = ['locking' => ['store' => 'mi_test', 'lease' => 10.0], 'journal' => ['timeouts' => ['connect' => 1, 'read' => 2]]];
        $this->boot(insight: $insight, extra: ['controllable_lock' => true]);
        self::assertSame('lease_not_safe', $this->actions()->capability('retry', 'failed')->reason, 'expiring store without declared operation budgets: disabled');
        $insight['transports'] = ['overrides' => ['failed' => ['operation_timeout' => 2.0], 'async' => ['operation_timeout' => 2.0]]];
        $this->boot(insight: $insight, extra: ['controllable_lock' => true]);
        self::assertTrue($this->actions()->capability('retry', 'failed')->isSupported());

        $id = $this->failedMessage('e-1');
        // refresh #0 belongs to the acquisition (native Lock::acquire with a TTL)
        ControllableLockStore::$loseAfterRefreshes = 1; // lost during the checks, before the audit
        $before = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Failed, 'lock_lost', null], [$before->status, $before->reason, $before->auditStatus]);
        ControllableLockStore::reset();
        ControllableLockStore::$loseAfterRefreshes = 2; // lost after the audit entry, before the send
        $afterAudit = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Failed, 'lock_lost', 'failed'], [$afterAudit->status, $afterAudit->reason, $afterAudit->auditStatus]);
        self::assertSame([], $this->queue('async'), 'no mutation after the lost lock');
        ControllableLockStore::reset();
        ControllableLockStore::$loseAfterRefreshes = 3; // lost during the send
        $during = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Unknown, 'lock_lost_during_action', true], [$during->status, $during->reason, $during->duplicatePossible]);
        self::assertCount(1, $this->queue('async'), 'the copy was sent');
        self::assertCount(1, $this->queue('failed'), 'no ack after the lost lock: the original stays');
        self::assertSame(['failed', 'unknown'], array_column($this->audits(), 'status'), 'the loss before the audit step left no entry');
    }

    public function testBatchLimitsDeduplicationAndControlledAbort(): void
    {
        $this->boot(insight: ['transports' => ['retry' => ['batch_limit' => 3]]]);
        $a = $this->failedMessage('b-1');
        $b = $this->failedMessage('b-2');
        $refused = $this->actions()->retryBatch('failed', [$a, $b, '0'.$a], $this->context());
        self::assertSame('invalid_ids', $refused->reason, 'validated for the whole request before the first operation');
        self::assertSame('non_canonical_id', $refused->items[0]->result->reason);
        self::assertSame('batch_limit_exceeded', $this->actions()->retryBatch('failed', [$a, $b, '998', '999'], $this->context())->reason);
        self::assertSame([], $this->audits());
        $batch = $this->actions()->retryBatch('failed', [$a, '999', $a, $b], $this->context());
        self::assertSame(ActionStatus::Partial, $batch->status, 'partially successful (one not found)');
        self::assertSame([$a], $batch->deduplicated);
        self::assertSame(['success' => 2, 'not_found' => 1], $batch->counts);
        self::assertSame([$a, '999', $b], array_map(static fn ($item): string => $item->id, $batch->items));
        self::assertCount(1, $this->audits(), 'one audit entry per batch');
        self::assertSame('batch_retry', $this->audits()[0]['action']);
        self::assertSame('partial', $batch->auditStatus);

        $this->boot(messenger: ['transports' => ['recording' => ['dsn' => 'mi-recording://recording']], 'routing' => [ActionMessage::class => 'recording']], insight: ['transports' => ['retry_declared_async_transports' => ['recording']]]);
        $ids = [$this->failedMessage('c-1'), $this->failedMessage('c-2'), $this->failedMessage('c-3')];
        RecordingTransport::$fail['recording'] = true;
        $aborted = $this->actions()->retryBatch('failed', $ids, $this->context());
        self::assertSame('stopped_after_ambiguous_outcome', $aborted->aborted, 'controlled abort after unknown');
        self::assertSame([ActionStatus::Unknown, ActionStatus::NotProcessed, ActionStatus::NotProcessed], array_map(static fn ($item): ActionStatus => $item->result->status, $aborted->items));
        self::assertCount(3, $this->queue('failed'), 'nothing removed');
    }

    public function testTheSoftBatchTimeBudget(): void
    {
        $this->boot(messenger: ['transports' => ['recording' => ['dsn' => 'mi-recording://recording']], 'routing' => [ActionMessage::class => 'recording']], insight: ['transports' => ['retry_declared_async_transports' => ['recording'], 'batch_time_budget' => 1]]);
        $ids = [$this->failedMessage('d-1'), $this->failedMessage('d-2')];
        RecordingTransport::$delay['recording'] = 1.1; // a running native operation is not interrupted
        $batch = $this->actions()->retryBatch('failed', $ids, $this->context());
        self::assertSame('time_budget_exceeded', $batch->aborted);
        self::assertSame([ActionStatus::Success, ActionStatus::NotProcessed], array_map(static fn ($item): ActionStatus => $item->result->status, $batch->items));
        self::assertCount(1, $this->queue('failed'));
    }

    public function testRemoveBatchAndEventsWithListenerIsolation(): void
    {
        $this->boot();
        ActionEventProbe::$fail = true;
        $ids = [$this->failedMessage('e-1'), $this->failedMessage('e-2')];
        $batch = $this->actions()->removeBatch('failed', $ids, $this->context(ActionSource::Cli));
        self::assertSame(ActionStatus::Success, $batch->status, 'a failing listener does not change the result');
        self::assertSame('success', $batch->auditStatus, 'nor the audit');
        self::assertSame([], $this->queue('failed'), 'nor repeat the mutation');
        $classes = array_map(get_class(...), ActionEventProbe::$events);
        self::assertSame([MessageRemovedEvent::class, MessageRemovedEvent::class, AdministrativeActionCompletedEvent::class], $classes, 'the other listeners still received every event');
        $completed = ActionEventProbe::$events[2];
        \assert($completed instanceof AdministrativeActionCompletedEvent);
        self::assertSame(['batch_remove', 'success', 'cli'], [$completed->action, $completed->status, $completed->source->value]);
        ActionEventProbe::reset();
        $retried = $this->actions()->retry('failed', $this->failedMessage('e-3'), $this->context(ActionSource::Api));
        self::assertInstanceOf(MessageRetriedEvent::class, ActionEventProbe::$events[0]);
        self::assertSame($retried->actionId, ActionEventProbe::$events[0]->actionId);
        self::assertSame(['async'], ActionEventProbe::$events[0]->sentTo);
    }

    public function testTheSameRulesForEverySource(): void
    {
        $this->boot(messenger: ['routing' => [ActionMessage::class => ['async', 'sync']]]);
        $id = $this->failedMessage('x-1');
        $reasons = [];
        foreach (ActionSource::cases() as $source) {
            $reasons[$source->value] = $this->actions()->retry('failed', $id, $this->context($source))->reason;
        }
        self::assertSame(['backend' => 'sync_sender', 'cli' => 'sync_sender', 'api' => 'sync_sender'], $reasons, 'no unprotected variant for direct service calls');
        $this->boot();
        foreach (ActionSource::cases() as $source) {
            $this->actions()->remove('failed', $this->failedMessage('x-'.$source->value), $this->context($source));
        }
        self::assertSame(['backend', 'cli', 'api'], array_column($this->audits(), 'source'));
    }

    public function testARefusedRetryNeverDispatchesTheApplicationFailureMessageInTheAdministrativeProcess(): void
    {
        // the native dispatch_on_failure middleware dispatches the failure message of a message
        // whose dispatch throws (no ReceivedStamp) - here an unrouted message whose handler would run synchronously
        $this->boot(messenger: ['routing' => [\Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage::class => 'async']], extra: ['dynamic_senders' => 'sync']);
        $id = $this->failedMessage('f-1', [new \Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp(new ActionMessage('on-failure'))], message: new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage('retried'));
        $refused = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame('sender_rejected', $refused->reason);
        self::assertSame([], ActionHandler::handled($this->stateDir()), 'no failure message handled in the administrative process');
        self::assertSame([], $this->queue('async'), 'and none sent');
        // the stamp stays with the message: a later real failure in a worker still dispatches it natively
        self::assertNotNull($this->decode('failed', $this->queue('failed')[0])->last(\Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp::class));
    }

    public function testASynchronousRefusalAfterAnEarlierSendIsUnknown(): void
    {
        // a declared sender dispatches the envelope again after the first sender stored a copy
        $this->boot(messenger: ['transports' => ['recording' => ['dsn' => 'mi-recording://recording']], 'routing' => [ActionMessage::class => ['async', 'recording']]], insight: ['transports' => ['retry_declared_async_transports' => ['recording']]]);
        $bus = $this->bus();
        RecordingTransport::$hook['recording'] = static function (Envelope $envelope) use ($bus): void {
            $bus->dispatch($envelope->with(new \Symfony\Component\Messenger\Stamp\ReceivedStamp('recording')));
        };
        // the bus without doctrine_transaction: the copy of the first sender is committed immediately
        $id = $this->failedMessage('q-1', [new BusNameStamp('messenger.bus.other')]);
        $result = $this->actions()->retry('failed', $id, $this->context());
        self::assertCount(1, $this->queue('async'), 'the first sender stored a copy');
        self::assertSame([ActionStatus::Unknown, true], [$result->status, $result->duplicatePossible], 'never reported as "nothing sent"');
        self::assertCount(1, $this->queue('failed'), 'original stays');
        self::assertSame([], ActionHandler::handled($this->stateDir()));
    }

    public function testFailingOrIneffectiveNativeAckAndRejectAreNeverReportedAsDone(): void
    {
        $this->boot(extra: ['extensions' => ['doctrine' => ['dbal' => ['wrapper_class' => TransportFaultConnection::class]]]]);
        $id = $this->failedMessage('k-1');
        // the ack of the original fails after the confirmed send: partial, the original stays, nothing repeated
        TransportFaultConnection::$delete = 'fail';
        $partial = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Partial, 'redispatched_original_not_removed', true, 'partial'], [$partial->status, $partial->reason, $partial->duplicatePossible, $partial->auditStatus]);
        self::assertCount(1, $this->queue('async'), 'the copy was sent exactly once');
        self::assertCount(1, $this->queue('failed'), 'the original stays');
        // the native reject fails: not confirmed
        TransportFaultConnection::$delete = 'fail';
        $failed = $this->actions()->remove('failed', $id, $this->context());
        self::assertSame([ActionStatus::Unknown, 'reject_unconfirmed', 'unknown'], [$failed->status, $failed->reason, $failed->auditStatus]);
        // the native reject has no effect (it reports nothing): the re-read finds the entry
        TransportFaultConnection::$delete = 'ignore';
        $present = $this->actions()->remove('failed', $id, $this->context());
        self::assertSame([ActionStatus::Unknown, 'still_present_after_reject', 'unknown'], [$present->status, $present->reason, $present->auditStatus]);
        self::assertCount(1, $this->queue('failed'));
        // the re-read after the reject fails: the removal is not confirmed although it happened
        TransportFaultConnection::failReadsAfterTheNextDelete();
        $unconfirmed = $this->actions()->remove('failed', $id, $this->context());
        TransportFaultConnection::reset();
        self::assertSame([ActionStatus::Unknown, 'removal_unconfirmed', 'unknown'], [$unconfirmed->status, $unconfirmed->reason, $unconfirmed->auditStatus]);
        self::assertSame([], $this->queue('failed'));
        self::assertSame(['partial', 'unknown', 'unknown', 'unknown'], array_column($this->audits(), 'status'));
    }

    public function testATransactionLeftOpenByTheSendIsNoConfirmedTargetPersistence(): void
    {
        $this->boot(extra: ['second_connection' => true, 'extensions' => ['doctrine' => ['dbal' => ['connections' => ['second' => ['wrapper_class' => TransportFaultConnection::class]]]]]], messenger: ['transports' => ['async_second' => ['dsn' => 'doctrine://second?queue_name=async_second&auto_setup=true']], 'routing' => [ActionMessage::class => 'async_second']]);
        $id = $this->failedMessage('p-1');
        $second = $this->service('doctrine.dbal.second_connection');
        \assert($second instanceof Connection);
        $target = $this->service('messenger.transport.async_second');
        \assert($target instanceof \Symfony\Component\Messenger\Transport\SetupableTransportInterface);
        $target->setup();
        TransportFaultConnection::$openTransactionOnInsert = true; // the pre-check before the send sees no transaction
        $result = $this->actions()->retry('failed', $id, $this->context());
        self::assertTrue($second->isTransactionActive(), 'the send left a transaction open on the target connection');
        $second->rollBack(); // the copy was never durable
        self::assertSame([ActionStatus::Unknown, 'target_persistence_unconfirmed', true, 'unknown'], [$result->status, $result->reason, $result->duplicatePossible, $result->auditStatus]);
        self::assertCount(1, $this->queue('failed'), 'no ack without confirmed target persistence: the original stays');
    }

    public function testADispatchThatFailsOrEndsBeforeTheSendingStage(): void
    {
        $this->boot();
        $middleware = $this->service(FailingMiddleware::class);
        \assert($middleware instanceof FailingMiddleware);
        $id = $this->failedMessage('w-1');
        $middleware->failAction = 1;
        $failed = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Failed, 'dispatch_failed_before_send', false, 'failed'], [$failed->status, $failed->reason, $failed->duplicatePossible, $failed->auditStatus]);
        self::assertSame([], $this->queue('async'), 'nothing sent');
        self::assertSame([], ActionHandler::handled($this->stateDir()), 'no handler, no failure message in the administrative process');
        $middleware->swallowAction = 1; // returns normally without reaching the sending stage
        $unobserved = $this->actions()->retry('failed', $id, $this->context());
        self::assertSame([ActionStatus::Unknown, 'send_unobserved', true, 'unknown'], [$unobserved->status, $unobserved->reason, $unobserved->duplicatePossible, $unobserved->auditStatus]);
        self::assertCount(1, $this->queue('failed'), 'never acknowledged without an observed send');
        self::assertSame([], $this->queue('async'));
    }

    public function testMessagesWithAnIncompleteClassAreUndecodable(): void
    {
        // the native PhpSerializer returns __PHP_Incomplete_Class with MessageDecodingFailedStamp
        $this->boot(messenger: ['routing' => ['*' => 'async']]);
        $id = $this->failedMessage('i-1');
        $row = $this->queue('failed')[0];
        $body = str_replace('ActionMessage\\"', 'ActionMessagX\\"', (string) self::s($row, 'body'), $count); // same length: a removed class (body is addslashes()-escaped)
        self::assertSame(1, $count);
        $this->businessConnection()->update('messenger_messages', ['body' => $body], ['id' => $id]);
        $inspector = $this->service('mi_test.queue_inspector');
        \assert($inspector instanceof \Vivace\MessengerInsightBundle\Transport\QueueInspector);
        $summary = $inspector->find('failed', $id);
        self::assertNotNull($summary);
        self::assertSame([false, null], [$summary->decodable, $summary->messageClass], 'no __PHP_Incomplete_Class as class');
        self::assertSame('undecodable', $this->actions()->retry('failed', $id, $this->context())->reason, 'never redispatched');
        self::assertSame([], $this->queue('async'));
    }

    public function testKillSwitchLeavesNoActionService(): void
    {
        $this->bootApp(['insight' => ['enabled' => false], 'no_schema' => true]);
        self::assertFalse($this->container()->has('mi_test.message_actions'), 'no administrative mutation through a disabled Insight');
        self::assertFalse($this->container()->has('mi_test.queue_inspector'));
        self::assertFalse($this->container()->has('mi_test.worker_monitor'));
    }

    /**
     * @param array<string, mixed> $insight
     * @param array<string, mixed> $messenger
     * @param array<string, mixed> $extra
     */
    private function boot(array $insight = [], array $messenger = [], array $extra = []): void
    {
        $this->bootApp(['insight' => array_replace_recursive(['workers' => ['enabled' => false]], $insight), 'messenger' => $messenger + ['routing' => [ActionMessage::class => 'async']]] + $extra);
        RecordingTransport::reset();
        ControllableLockStore::reset();
        ActionEventProbe::reset();
    }

    /**
     * A message as the native failure forwarding stores it (SendFailedMessageToFailureTransportListener).
     *
     * @param list<\Symfony\Component\Messenger\Stamp\StampInterface> $stamps
     */
    private function failedMessage(string $id, array $stamps = [], bool $fail = false, int $queuedAgoMs = 0, ?object $message = null): string
    {
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->send(new Envelope($message ?? new ActionMessage($id, $fail), [
            new BusNameStamp('messenger.bus.default'),
            new TraceStamp(self::TRACE, (int) floor(microtime(true) * 1000) - $queuedAgoMs),
            new AttemptStamp(3),
            new RedeliveryStamp(2),
            new \Vivace\MessengerInsightBundle\Stamp\EnqueueStamp((int) floor(microtime(true) * 1000) - $queuedAgoMs),
            ErrorDetailsStamp::create(new \DomainException('boom secret-123')),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
            ...$stamps,
        ]));

        return self::scalarText($this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'"));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queue(string $queue): array
    {
        if (!$this->businessConnection()->createSchemaManager()->tablesExist(['messenger_messages'])) {
            return [];
        }

        return array_values($this->businessConnection()->fetchAllAssociative('SELECT * FROM messenger_messages WHERE queue_name = ? ORDER BY id', [$queue]));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(string $transport, array $row): Envelope
    {
        $object = $this->service('messenger.transport.'.$transport);
        \assert($object instanceof \Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface);
        $envelope = $object->find((string) self::s($row, 'id'));
        self::assertNotNull($envelope);

        return $envelope;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function audits(): array
    {
        return array_values($this->journalConnection()->fetchAllAssociative('SELECT * FROM messenger_audit ORDER BY id'));
    }

    private function actions(): MessageActions
    {
        $actions = $this->service('mi_test.message_actions');
        \assert($actions instanceof MessageActions);

        return $actions;
    }

    private function repository(): AuditRepository
    {
        $repository = $this->service('mi_test.audit_repository');
        \assert($repository instanceof AuditRepository);

        return $repository;
    }

    private function context(ActionSource $source = ActionSource::Backend): ActionContext
    {
        return new ActionContext('admin', $source, 'test');
    }
}
