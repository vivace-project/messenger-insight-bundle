<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;
use Vivace\MessengerInsightBundle\Transport\Capability;
use Vivace\MessengerInsightBundle\Transport\CountState;
use Vivace\MessengerInsightBundle\Transport\MessageListing;
use Vivace\MessengerInsightBundle\Transport\QueueInspector;
use Vivace\MessengerInsightBundle\Transport\TransportInfo;

/**
 * TransportRegistry and QueueInspector on the native test transports: discovery and failure mapping from native
 * structures, capabilities from the actual receiver, count states
 * never shown as 0, bounded listings, undecodable messages, payload view limits, bounded reverse lookup.
 *
 * Proves [test-plan/TM-45]
 */
final class TransportInspectionTest extends InsightTestCase
{
    private const string TRACE = '0190a8d6-2222-7000-8000-000000000002';

    public function testDiscoveryCategoriesAndCapabilities(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $infos = [];
        foreach ($this->inspector()->transports() as $info) {
            $infos[$info->name] = $info;
        }
        $scheduler = class_exists(\Symfony\Component\Scheduler\Schedule::class) ? ['scheduler_mi_attr', 'scheduler_mi_dup', 'scheduler_mi_main', 'scheduler_mi_mh', 'scheduler_mi_run', 'scheduler_mi_trigger'] : [];
        self::assertSame(['async', 'async_b', 'bench', 'failed', ...$scheduler, 'sync'], array_keys($infos), 'every configured transport, no name heuristics');
        foreach ($scheduler as $name) {
            self::assertSame(TransportInfo::CATEGORY_SCHEDULER, $infos[$name]->category, $name);
        }
        self::assertSame(TransportInfo::CATEGORY_FAILURE, $infos['failed']->category);
        self::assertSame(TransportInfo::CATEGORY_SYNC, $infos['sync']->category);
        self::assertSame([TransportInfo::FAILURE_KNOWN, 'failed'], [$infos['async']->failureMapping, $infos['async']->failureTransport], 'from the native failure listener structure');
        self::assertSame('DoctrineTransport', $infos['async']->class, 'type without DSN');
        self::assertSame(Capability::NOT_APPLICABLE, $infos['sync']->count->state);
        self::assertSame(Capability::NOT_APPLICABLE, $infos['async']->retry->state, 'Insight retries failure messages');
        self::assertTrue($infos['failed']->retry->isSupported());
        self::assertTrue($infos['failed']->remove->isSupported(), 'failure transport: capability, no opt-in');
        self::assertSame('remove_not_enabled', $infos['async']->remove->reason, 'listable alone is no remove guarantee');
        self::assertSame('process_local_transport', $infos['bench']->remove->reason);
        self::assertSame('doctrine_available', $infos['async']->countSemantics);
        self::assertSame('in_memory_process', $infos['bench']->countSemantics);
    }

    public function testCountStatesAndCaching(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'transports' => ['count_cache_ttl' => 60]], 'messenger' => ['routing' => [ActionMessage::class => 'async']]]);
        $first = $this->inspector()->count('async');
        self::assertSame([CountState::Ok, 0, false], [$first->state, $first->count, $first->stale], 'a real zero');
        $this->bus()->dispatch(new ActionMessage('c-1'));
        $cached = $this->inspector()->count('async');
        self::assertSame([0, true], [$cached->count, $cached->stale], 'successful count reused within its TTL and marked stale');
        $sync = $this->inspector()->count('sync');
        self::assertSame([CountState::NotApplicable, null], [$sync->state, $sync->count], 'never 0 for not applicable');
        self::assertSame(CountState::Unknown, $this->inspector()->count('nope')->state);
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'transports' => ['count_cache_ttl' => 0]], 'messenger' => ['routing' => [ActionMessage::class => 'async']]]);
        $this->bus()->dispatch(new ActionMessage('c-2'));
        $this->bus()->dispatch(new ActionMessage('c-3'), [new DelayStamp(60_000)]);
        self::assertSame(1, $this->inspector()->count('async')->count, 'Doctrine counts only currently available messages (delayed not counted)');
    }

    public function testBoundedListingsUndecodableMessagesAndDetails(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'transports' => ['list_limit' => 2]], 'messenger' => ['routing' => [ActionMessage::class => 'async']]]);
        foreach (['l-1', 'l-2', 'l-3'] as $id) {
            $this->failedMessage($id);
        }
        $this->businessConnection()->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('not php', '{\"type\":\"Unknown\\\\\\\\Gone\"}', 'failed', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $listing = $this->inspector()->list('failed');
        self::assertSame([MessageListing::OK, 2, true], [$listing->state, \count($listing->messages), $listing->limitReached], 'default limit, more may exist');
        $all = $this->inspector()->list('failed', 10);
        self::assertCount(4, $all->messages, 'one undecodable message does not break the listing');
        $broken = array_values(array_filter($all->messages, static fn ($m): bool => !$m->decodable));
        self::assertCount(1, $broken);
        self::assertNull($broken[0]->messageClass, 'no invented class');
        $first = array_values(array_filter($all->messages, static fn ($m): bool => $m->decodable))[0] ?? self::fail('no decodable message');
        self::assertSame([ActionMessage::class, self::TRACE, 3, 'async', \DomainException::class], [$first->messageClass, $first->traceId, $first->attempt, $first->originalTransport, $first->errorClass]);
        self::assertSame('boom ***', $first->errorMessage, 'error text redacted (MaskingRedactor)');
        self::assertContains(SentToFailureTransportStamp::class, $first->stamps);
        $detail = $this->inspector()->find('failed', $first->id);
        self::assertSame($first->id, $detail?->id);
        self::assertNull($this->inspector()->find('failed', '999999'));
        foreach ([0, 501] as $invalid) {
            try {
                $this->inspector()->list('failed', $invalid);
                self::fail('invalid limit accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->inspector()->find('failed', '0'.$first->id);
    }

    public function testPayloadViewIsRedactedBoundedAndCanBeDisabledGlobally(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->send(new Envelope(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage('p-1', 'top-secret-value', ['note' => 'SECRET-abc']), [new SentToFailureTransportStamp('async'), new RedeliveryStamp(0)]));
        $id = self::scalarText($this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'"));
        $payload = $this->inspector()->payload('failed', $id);
        self::assertIsArray($payload);
        $json = (string) json_encode($payload);
        self::assertStringNotContainsString('top-secret-value', $json, 'redacted before display');
        self::assertStringNotContainsString('SECRET-abc', $json);
        self::assertStringContainsString('p-1', $json);
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'transports' => ['allow_payload_view' => false]]]);
        $id = $this->failedMessage('p-2');
        self::assertNull($this->inspector()->payload('failed', $id));
        self::assertSame('payload_view_disabled', $this->inspector()->transport('failed')?->payload->reason);
    }

    public function testBoundedReverseLookup(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'transports' => ['failure_lookup_limit' => 2]]]);
        $this->failedMessage('f-1');
        $result = $this->inspector()->findFailures(strtoupper(self::TRACE));
        self::assertSame([1, true, true], [$result->count(), $result->unique(), $result->complete]);
        $this->failedMessage('f-2');
        $this->failedMessage('f-3');
        $limited = $this->inspector()->findFailures(self::TRACE);
        self::assertSame(2, $limited->count(), 'at most the configured number of loaded messages');
        self::assertFalse($limited->complete, 'limit reached: incomplete, "not found" is no proof of absence');
        self::assertTrue($limited->transports['failed']['limit_reached']);
    }

    public function testConfiguredNamesMustBeTransports(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->bootApp(['insight' => ['transports' => ['overrides' => ['nope' => ['allow_remove' => true]]]], 'no_schema' => true]);
    }

    private function failedMessage(string $id): string
    {
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->send(new Envelope(new ActionMessage($id), [
            new BusNameStamp('messenger.bus.default'),
            new TraceStamp(self::TRACE, null),
            new \Vivace\MessengerInsightBundle\Stamp\AttemptStamp(3),
            ErrorDetailsStamp::create(new \DomainException('boom SECRET-123')),
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
        ]));

        return self::scalarText($this->businessConnection()->fetchOne("SELECT MAX(id) FROM messenger_messages WHERE queue_name = 'failed'"));
    }

    private function inspector(): QueueInspector
    {
        $inspector = $this->service('mi_test.queue_inspector');
        \assert($inspector instanceof QueueInspector);

        return $inspector;
    }
}
