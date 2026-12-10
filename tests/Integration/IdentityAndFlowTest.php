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
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics;
use Vivace\MessengerInsightBundle\Flow\FlowResolver;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ChildMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;

/**
 * Native identities and flows: native
 * message, correlation and causation ids are taken over only when the application enables identity_stamps; follow-up
 * messages get their own trace and inherit no Insight stamp; retries keep the native id; the FlowResolver rebuilds the
 * observed flow from lean journal projections.
 *
 * Proves [test-plan/TM-24, TM-25]
 */
final class IdentityAndFlowTest extends InsightTestCase
{
    public function testNativeIdentitiesAreTakenOverAndFollowUpMessagesStartTheirOwnTrace(): void
    {
        $this->app(true);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('id1', failTimes: 1, dispatchChild: true), [new LabelStamp('parent label'), new TagsStamp('parent-tag')]));
        $this->consume(['pol_async'], 2);
        $rows = $this->executions();
        $parents = array_values(array_filter($rows, static fn (array $r): bool => PolicyMessage::class === $r['message_class']));
        $children = array_values(array_filter($rows, static fn (array $r): bool => ChildMessage::class === $r['message_class']));
        self::assertSame(['retrying', 'handled'], self::col($parents, 'outcome'));
        self::assertCount(2, $children);
        $messageId = self::s($parents[0], 'message_id');
        self::assertNotNull($messageId);
        self::assertSame([$messageId, $messageId], self::col($parents, 'message_id'), 'a retry keeps the native message id');
        self::assertSame(self::col($parents, 'correlation_id'), self::col($children, 'correlation_id'), 'one native correlation for the flow');
        self::assertSame([$messageId, $messageId], self::col($children, 'causation_id'), 'native causation of the follow-up messages');
        self::assertNotSame(self::s($children[0], 'message_id'), self::s($children[1], 'message_id'), 'every dispatch its own native message id');
        self::assertNotContains(self::s($parents[0], 'trace_id'), self::col($children, 'trace_id'), 'a follow-up message starts its own trace');
        self::assertSame([null, null], self::col($children, 'label'), 'no inherited label');
        self::assertSame([[], []], [self::a($children[0], 'tags'), self::a($children[1], 'tags')], 'no inherited tags');
        self::assertTrue($this->identityStamps());

        $flow = $this->flows()->forExecution((string) self::s($children[1], 'execution_id'));
        self::assertNull($flow->incompleteReason);
        self::assertSame(self::s($parents[0], 'correlation_id'), $flow->correlationId);
        self::assertCount(1, $flow->roots);
        $root = $flow->roots[0];
        self::assertSame([$messageId, 'handled', true, 2, 2], [$root->messageId, $root->outcome, $root->retried, $root->executions, $root->attempts]);
        self::assertCount(2, $root->children, 'two follow-up messages under their cause');
        self::assertTrue($root->children[1]->current);
        self::assertTrue($flow->isComplete());
    }

    public function testWithoutIdentityStampsNoNativeIdIsInventedAndTheFlowStaysLimited(): void
    {
        $this->app(false);
        $this->bus()->dispatch(new PolicyMessage('id2', failTimes: 1));
        $this->consume(['pol_async'], 2);
        $rows = $this->executions();
        self::assertSame([null, null], self::col($rows, 'message_id'));
        self::assertSame([null, null], self::col($rows, 'correlation_id'));
        self::assertFalse($this->identityStamps(), 'Insight never enables identity_stamps');
        $flow = $this->flows()->forExecution((string) self::s($rows[1], 'execution_id'));
        self::assertSame('no_correlation', $flow->incompleteReason);
        self::assertCount(1, $flow->roots, 'only the executions of the same logical message (by trace)');
        self::assertSame(2, $flow->roots[0]->executions);
        self::assertSame('not_found', $this->flows()->forExecution(Uuid::v7()->toRfc4122())->incompleteReason);
        self::assertSame('not_found', $this->flows()->forExecution('not-a-uuid')->incompleteReason);
    }

    public function testIdentitiesOnAnotherBus(): void
    {
        $this->app(true);
        $this->bus('other')->dispatch(new PolicyMessage('id3'));
        $this->consume(['pol_async']);
        $row = $this->executions()[0];
        self::assertSame('messenger.bus.other', self::s($row, 'bus'));
        self::assertNotNull(self::s($row, 'message_id'));
        self::assertSame(self::s($row, 'message_id'), self::s($row, 'correlation_id'), 'the start of a flow');
    }

    public function testAutoTraceCanBeOverriddenPerReceivingTransport(): void
    {
        $this->bootApp([
            'messenger' => [
                'transports' => [
                    'pol_async' => ['dsn' => 'doctrine://default?queue_name=pol_async&auto_setup=true', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
                    'pol_plain' => ['dsn' => 'doctrine://default?queue_name=pol_plain&auto_setup=true', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
                ],
                'routing' => [PolicyMessage::class => ['pol_async', 'pol_plain']],
            ],
            'insight' => ['tracking' => ['auto_trace' => false], 'transports' => ['overrides' => ['pol_async' => ['auto_trace' => true]]]],
        ]);
        $this->bus()->dispatch(new PolicyMessage('id4', failTimes: 4)); // both attempts of both transports fail
        $this->consume(['pol_async'], 2);
        $this->consume(['pol_plain'], 2);
        $rows = $this->executions();
        $byTransport = [];
        foreach ($rows as $row) {
            $byTransport[(string) self::s($row, 'transport')][] = self::s($row, 'trace_id');
        }
        self::assertCount(1, array_unique($byTransport['pol_async'] ?? []), 'auto_trace on for this receiving transport: the retry continues the trace');
        self::assertCount(2, array_unique($byTransport['pol_plain'] ?? []), 'auto_trace off: every attempt its own trace');
    }

    private function app(bool $identityStamps): void
    {
        $this->bootApp([
            'messenger' => [
                'identity_stamps' => $identityStamps,
                'transports' => ['pol_async' => ['dsn' => 'doctrine://default?queue_name=pol_async&auto_setup=true', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]]],
                'routing' => [PolicyMessage::class => ['pol_async']],
            ],
            'insight' => ['tracking' => ['sync' => true]],
        ]);
    }

    private function flows(): FlowResolver
    {
        $resolver = $this->service('vivace_messenger_insight.flow_resolver');
        \assert($resolver instanceof FlowResolver);

        return $resolver;
    }

    private function identityStamps(): ?bool
    {
        $diagnostics = $this->service('vivace_messenger_insight.integration_diagnostics');
        \assert($diagnostics instanceof IntegrationDiagnostics);
        $identity = $diagnostics->report()['identity_stamps'];
        \assert(\is_array($identity) && (null === $identity['enabled'] || \is_bool($identity['enabled'])));

        return $identity['enabled'];
    }
}
