<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * The completion of an audit entry keeps what was recorded before the action (the reason of the actor and the request
 * details) next to the result; the details stay bounded.
 *
 * Proves [test-plan/TM-84]
 */
final class AuditDetailsTest extends InsightTestCase
{
    public function testTheCompletionKeepsTheReasonAndTheRequestDetails(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $writer = $this->service('mi_test.audit_writer');
        \assert($writer instanceof AuditWriter);
        $id = $writer->begin('schedule_pause', new ActionContext('cli:ops', ActionSource::Cli, 'maintenance window'), 'schedule', 'mi_main', null, ['schedule' => 'mi_main']);
        self::assertSame('success', $writer->complete($id, 'success', ['status' => 'success', 'reason' => 'paused']));

        $details = $this->details($id);
        $request = $details['request'] ?? null;
        \assert(\is_array($request));
        ksort($request); // a stored JSON object keeps no key order (MySQL sorts its keys)
        self::assertSame(['reason' => 'maintenance window', 'schedule' => 'mi_main'], $request, 'the reason of the actor and the request survive the completion');
        self::assertSame(['success', 'paused'], [$details['status'] ?? null, $details['reason'] ?? null], 'the result keys stay where they were');

        $large = $writer->begin('batch_retry', new ActionContext('cli:ops', ActionSource::Cli), 'transport', 'failed', null, ['ids' => array_map(static fn (int $i): string => str_repeat('x', 40).$i, range(1, 300))]);
        $writer->complete($large, 'partial', ['items' => array_map(static fn (int $i): array => ['id' => str_repeat('y', 40).$i, 'status' => 'success'], range(1, 300))]);
        self::assertLessThanOrEqual(AuditWriter::MAX_DETAILS_BYTES, \strlen((string) json_encode($this->details($large))), 'still bounded');
    }

    public function testALargeRequestKeepsItsKeysWithShortenedValues(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $writer = $this->service('mi_test.audit_writer');
        \assert($writer instanceof AuditWriter);
        $classes = array_map(static fn (int $i): string => 'App\\Message\\'.str_repeat('Long', 30).$i, range(1, 50));
        $id = $writer->begin('journal_prune', new ActionContext('cli:ops', ActionSource::Cli, 'cleanup'), 'journal', null, null, ['request' => ['scope' => 'executions', 'classes' => $classes], 'batch_size' => 5000, 'keep_per_task' => 10]);
        $writer->complete($id, 'success', ['executions' => ['handled' => 3]]);

        $request = $this->details($id)['request'] ?? null;
        \assert(\is_array($request));
        self::assertSame(['cleanup', 5000, 10, 'executions'], [$request['reason'] ?? null, $request['batch_size'] ?? null, $request['keep_per_task'] ?? null, \is_array($request['request'] ?? null) ? ($request['request']['scope'] ?? null) : null], 'what was requested stays readable');
        $kept = \is_array($request['request'] ?? null) && \is_array($request['request']['classes'] ?? null) ? $request['request']['classes'] : [];
        self::assertNotEmpty($kept, 'the class list is shortened, not dropped');
        self::assertLessThan(50, \count($kept));
        self::assertSame(['handled' => 3], $this->details($id)['executions'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function details(string $actionId): array
    {
        $connection = $this->journalConnection();
        $raw = $connection->fetchOne('SELECT details FROM messenger_audit WHERE action_id = ?', [Uuid::fromString($actionId)], ['uuid']);
        /** @var array<string, mixed>|null $decoded */
        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
        \assert(\is_array($decoded));

        return $decoded;
    }
}
