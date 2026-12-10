<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReportChannel;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;
use Vivace\MessengerInsightBundle\Tracking\TrackingPolicy;

/**
 * Strict, versioned K2 report contract on the receiving side.
 * Every required field is validated; a damaged required value rejects the report, unknown additional fields are
 * ignored; only plain scalars/arrays with valid UTF-8 within depth and element budgets are accepted before anything is
 * re-encoded; the handler total budget and the capture policy of the receiving delivery apply. Rejected reports are
 * handled like missing ones. The cache backend remains its own trust boundary.
 */
final class ReportContractTest extends TestCase
{
    public static int $serializeCalls = 0;

    /**
     * @return iterable<string, array{\Closure(array<mixed>): array<mixed>}>
     */
    public static function damagedReports(): iterable
    {
        $top = static fn (string $key, mixed $value): \Closure => static function (array $r) use ($key, $value): array {
            $r[$key] = $value;

            return $r;
        };
        $without = static fn (string $key): \Closure => static function (array $r) use ($key): array {
            unset($r[$key]);

            return $r;
        };
        $exec = static fn (string $key, mixed $value): \Closure => static function (array $r) use ($key, $value): array {
            \assert(\is_array($r['execution']));
            $r['execution'][$key] = $value;

            return $r;
        };
        yield 'missing executor pid' => [$without('executor_pid')];
        yield 'executor pid zero' => [$top('executor_pid', 0)];
        yield 'executor pid as string' => [$top('executor_pid', '42')];
        yield 'missing handler_started' => [$without('handler_started')];
        yield 'handler_started of wrong type' => [$top('handler_started', 'yes')];
        yield 'negative journal errors' => [$top('journal_errors', -1)];
        yield 'negative journal drops' => [$top('journal_dropped', -3)];
        yield 'missing journal errors' => [$without('journal_errors')];
        yield 'invalid finished time' => [$top('finished_at_ms', -5)];
        yield 'finished time as string' => [$top('finished_at_ms', '2026-12-01')];
        yield 'missing truncated flag' => [$without('truncated')];
        yield 'execution of wrong type' => [$top('execution', 'x')];
        yield 'invalid attempt' => [$exec('attempt', 0)];
        yield 'attempt as string' => [$exec('attempt', '2')];
        yield 'missing attempt key' => [static function (array $r): array {
            \assert(\is_array($r['execution']));
            unset($r['execution']['attempt']);

            return $r;
        }];
        yield 'empty message class' => [$exec('message_class', '')];
        yield 'execution handler proof contradicts the report' => [$exec('handler_started', false)];
        yield 'handlers without names' => [$exec('handlers', [['status' => 'success']])];
        yield 'handler with unknown status' => [$exec('handlers', [['name' => 'H', 'status' => 'maybe']])];
        yield 'handlers as map' => [$exec('handlers', ['a' => ['name' => 'H', 'status' => 'success']])];
        yield 'missing handlers_truncated' => [static function (array $r): array {
            \assert(\is_array($r['execution']));
            unset($r['execution']['handlers_truncated']);

            return $r;
        }];
        // valid entries (schema), only the total exceeds the handler details budget
        yield 'handler total above the handler details budget' => [$exec('handlers', array_map(static fn (int $i): array => ['name' => 'H'.$i, 'status' => 'success', 'run_ms' => 1, 'memory_delta' => null, 'error_class' => null, 'result' => str_repeat('r', 15_000)], range(1, 10)))];
        yield 'handler entries although no handler started (both levels)' => [static function (array $r): array {
            \assert(\is_array($r['execution']));
            $r['handler_started'] = false;
            $r['execution']['handler_started'] = false; // consistent flags, but entries without a positive handler proof
            $r['execution']['handlers'] = [['name' => 'H', 'status' => 'success', 'run_ms' => 1, 'memory_delta' => null, 'error_class' => null]];

            return $r;
        }];
        yield 'invalid UTF-8 in the label' => [$exec('label', "Label \xFF")];
        yield 'invalid UTF-8 in the transport' => [$exec('transport', "async\xFE")];
        yield 'invalid UTF-8 in the payload' => [$exec('payload', ['text' => "a\xFFb"])];
        yield 'invalid UTF-8 in a key' => [$exec('payload', ["k\xFF" => 1])];
        yield 'object nested in the payload' => [$exec('payload', ['x' => new \ArrayObject([1])])];
        yield 'too deep structure' => [$exec('payload', self::deep(40))];
        yield 'too wide structure' => [$exec('payload', range(1, 40_000))];
        yield 'infinite float' => [$exec('run_ms', \INF)];
        // versioned handler representation
        $handler = static fn (array $entry): \Closure => $exec('handlers', [$entry]);
        $base = ['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null];
        $without = static function (array $entry, string $key): array {
            unset($entry[$key]);

            return $entry;
        };
        yield 'handler without run_ms' => [$handler($without($base, 'run_ms'))];
        yield 'handler without error_class' => [$handler($without($base, 'error_class'))];
        yield 'handler with negative run time' => [$handler(['run_ms' => -1] + $base)];
        yield 'handler run time as string' => [$handler(['run_ms' => '1.5'] + $base)];
        yield 'handler memory delta as string' => [$handler(['memory_delta' => '10'] + $base)];
        yield 'handler error class not a string' => [$handler(['status' => 'failed', 'error_class' => 42] + $base)];
        yield 'handler error class empty' => [$handler(['status' => 'failed', 'error_class' => ''] + $base)];
        yield 'successful handler with an error class' => [$handler(['error_class' => 'RuntimeException'] + $base)];
        yield 'failed handler without an error class' => [$handler(['status' => 'failed'] + $base)];
        yield 'result truncation mark not true' => [$handler(['result_truncated' => 'yes'] + $base)];
        yield 'result truncation mark false' => [$handler(['result_truncated' => false] + $base)];
        yield 'handler name not a string' => [$handler(['name' => ['H']] + $base)];
        yield 'handler run time not representable' => [$handler(['run_ms' => \INF] + $base)];
        yield 'failed handler with a result' => [$handler(['status' => 'failed', 'error_class' => 'RuntimeException', 'result' => 'r'] + $base)];
    }

    /**
     * Unknown fields of a handler entry never reach the journal's handler JSON, also not as an alternative
     * result field against a disabled result capture; every legitimate field of the executor is kept.
     */
    public function testUnknownHandlerFieldsAreNotTakenOver(): void
    {
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $legitimate = ['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => -20, 'error_class' => null, 'result' => ['n' => 1, '@truncated' => 'depth'], 'result_truncated' => true];
        $failed = ['name' => 'App\\F::__invoke', 'status' => 'failed', 'run_ms' => null, 'memory_delta' => null, 'error_class' => 'RuntimeException'];
        $data['execution']['handlers'] = [$legitimate + ['output' => 'secret result', 'debug' => ['trace' => 'x']], $failed + ['stack' => 'frames']];
        $receiving = new TrackingDecision(true, true, true, false);
        $report = ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits(), $receiving);
        self::assertNotNull($report);
        self::assertNotNull($report->execution);
        self::assertSame([$legitimate, $failed], $report->execution['handlers'], 'filtered when read (first layer)');
        $delivery = new DeliveryContext('d-q01', 'async', Time::nowMs(), null, 2, $receiving);
        $report->applyTo($delivery);
        self::assertSame([$legitimate, $failed], $delivery->execution?->handlers, 'legitimate fields kept, unknown fields dropped');
    }

    /**
     * For a mail message the receiving process decides itself (TrackingPolicy) and never takes over
     * a payload or a handler result (SentMessage with the whole email) from a report.
     */
    public function testMailProtectionAppliesToTakenOverReports(): void
    {
        $receiving = (new TrackingPolicy(capturePayload: true, captureHandlerResults: true))->decide(new Envelope(new SendEmailMessage(new Email())), DispatchKind::Worker);
        self::assertTrue($receiving->tracked);
        foreach (['handlers' => [['name' => 'mailer.messenger.message_handler', 'status' => 'success', 'run_ms' => 1, 'memory_delta' => 0, 'error_class' => null, 'result' => ['to' => 'a@example.org']]], 'payload' => ['to' => 'a@example.org']] as $key => $value) {
            $data = self::validReport();
            \assert(\is_array($data['execution']));
            $data['execution'][$key] = $value;
            self::assertNull(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits(), $receiving), $key.' of a mail message is never taken over');
        }
    }

    public function testAnAlternativeResultFieldDoesNotBypassADisabledResultCapture(): void
    {
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $data['execution']['handlers'] = [['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null, 'output' => 'secret result', 'value' => ['card' => '4111']]];
        $receiving = new TrackingDecision(true, false, false, false);
        $pool = new ArrayAdapter();
        $channel = new ExecutionReportChannel($pool, 300, 300, 262_144, new Limits());
        $item = $pool->getItem(ExecutionReportChannel::key('d-q01'));
        $item->set($data);
        $pool->save($item);
        $report = $channel->take('d-q01', $receiving);
        self::assertNotNull($report);
        $delivery = new DeliveryContext('d-q01', 'async', Time::nowMs(), null, 2, $receiving);
        $report->applyTo($delivery);
        self::assertNotNull($delivery->execution);
        self::assertSame([['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null]], $delivery->execution->handlers);
        self::assertStringNotContainsString('secret', (string) json_encode($delivery->execution->handlers));
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $damage
     */
    #[DataProvider('damagedReports')]
    public function testDamagedRequiredValuesRejectTheReport(\Closure $damage): void
    {
        $data = self::validReport();
        self::assertNotNull(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits()), 'baseline accepted');
        self::assertNull(ExecutionReport::fromArray($damage($data), 'd-q01', 262_144, new Limits()));
    }

    /**
     * Additive optional field of version 1. Only exactly true counts and only for a delivery without
     * handler start and without execution; an older report without the field is no inbox decision.
     */
    public function testTheInboxDecisionIsAnOptionalAdditiveField(): void
    {
        $data = self::validReport();
        $data['handler_started'] = false;
        $data['execution'] = null;
        $without = ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits());
        self::assertNotNull($without, 'a version 1 report without the field stays valid (rolling deployment)');
        self::assertFalse($without->inboxDuplicate);
        $data['inbox_duplicate'] = true;
        self::assertTrue(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits())?->inboxDuplicate);
        foreach (['yes', 1, null, []] as $damaged) {
            $data['inbox_duplicate'] = $damaged;
            self::assertFalse(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits())?->inboxDuplicate);
        }
        $data = self::validReport();
        $data['inbox_duplicate'] = true;
        self::assertFalse(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits())?->inboxDuplicate, 'handlers ran: never a skip');
    }

    public function testUnknownAdditionalFieldsAreIgnored(): void
    {
        $data = self::validReport();
        $data['future_field'] = ['anything' => true];
        \assert(\is_array($data['execution']));
        $data['execution']['future_metric'] = 7;
        $report = ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits());
        self::assertNotNull($report);
        self::assertArrayNotHasKey('future_metric', $report->execution ?? []);
    }

    public function testNoApplicationCodeRunsToMeasureAnInvalidReport(): void
    {
        self::$serializeCalls = 0;
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $data['execution']['payload'] = ['x' => new SerializeSpy()];
        self::assertNull(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits()));
        self::assertSame(0, self::$serializeCalls, 'no __serialize() of foreign objects for the size check');
    }

    /**
     * The handler count is limited on read independently of the byte budget.
     */
    public function testMoreThanMaxHandlersRejectTheReportEvenWithinTheByteBudget(): void
    {
        $entry = static fn (int $i): array => ['name' => 'H'.$i, 'status' => 'success', 'run_ms' => 1, 'error_class' => null];
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $data['execution']['handlers'] = array_map($entry, range(1, ExecutionReport::MAX_HANDLERS));
        self::assertNotNull(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits()), 'exactly MAX_HANDLERS: accepted');
        $data['execution']['handlers'] = array_map($entry, range(1, ExecutionReport::MAX_HANDLERS + 1));
        self::assertLessThan((new Limits())->handlerDetailsBytes, \strlen((string) json_encode($data['execution']['handlers'])), 'precondition: within the byte budget');
        self::assertNull(ExecutionReport::fromArray($data, 'd-q01', 262_144, new Limits()), 'MAX_HANDLERS + 1: rejected');
    }

    /**
     * A value that cannot be encoded is a limit violation, never a size of zero. Through
     * fromArray() the structural check already excludes every non-encodable value; this second line of defense is only
     * reachable directly (white box).
     */
    /**
     * Final mutation run (B4, B4b, B2b): the defense layers are checked individually (white box), because later layers
     * (JSON check of payloads and results, allowlists) would otherwise mask a missing earlier one.
     */
    public function testEveryDefenseLayerRejectsOnItsOwn(): void
    {
        $plain = new \ReflectionMethod(ExecutionReport::class, 'plain');
        $check = static function (array $value) use ($plain): bool {
            $nodes = 0;
            $bytes = 0;
            $args = [$value, 0, &$nodes, 1_000, &$bytes, 10_000];

            return (bool) $plain->invokeArgs(null, $args);
        };
        self::assertTrue($check(['ok' => 'value']), 'precondition');
        self::assertFalse($check(['v' => "a\xFFb"]), 'invalid UTF-8 value rejected by the structural check itself');
        self::assertFalse($check(["k\xFF" => 1]), 'invalid UTF-8 key rejected by the structural check itself');
        self::assertFalse($check(['v' => str_repeat('x', 10_001)]), 'byte budget for values');
        self::assertFalse($check([str_repeat('k', 10_001) => 1]), 'byte budget for keys');
        // second layer: the context of an (internally constructed) report keeps only the versioned handler fields
        $data = self::validReport();
        \assert(\is_array($data['execution']));
        $execution = $data['execution'];
        $execution['handlers'] = [['name' => 'H', 'status' => 'success', 'run_ms' => 1, 'memory_delta' => null, 'error_class' => null, 'secret' => 'x']];
        $report = (new \ReflectionClass(ExecutionReport::class))->newInstanceWithoutConstructor();
        foreach (['deliveryId' => 'd-q01', 'executorPid' => 1, 'handlerStarted' => true, 'finishedAtMs' => null, 'journalErrors' => 0, 'journalDropped' => 0, 'execution' => $execution, 'truncated' => false, 'contradictoryTimes' => 0, 'inboxDuplicate' => false] as $property => $value) {
            (new \ReflectionProperty(ExecutionReport::class, $property))->setValue($report, $value);
        }
        $delivery = new DeliveryContext('d-q01', 'async', Time::nowMs(), null, 2, new TrackingDecision(true, true, true, false));
        $report->applyTo($delivery);
        self::assertSame([['name' => 'H', 'status' => 'success', 'run_ms' => 1, 'memory_delta' => null, 'error_class' => null]], $delivery->execution?->handlers);
    }

    public function testAFailedEncodingIsNeverWithinTheLimit(): void
    {
        $encodedWithin = new \ReflectionMethod(ExecutionReport::class, 'encodedWithin');
        self::assertTrue($encodedWithin->invoke(null, ['ok' => 'value'], 1024), 'precondition: encodable value within the limit');
        self::assertFalse($encodedWithin->invoke(null, ['bad' => "\xFF"], 1024), 'invalid UTF-8: not encodable, not within');
        self::assertFalse($encodedWithin->invoke(null, ['nan' => \NAN], 1024), 'NAN: not encodable, not within');
    }

    /**
     * @return iterable<string, array{TrackingDecision, \Closure(array<mixed>): array<mixed>}>
     */
    public static function policyViolations(): iterable
    {
        yield 'payload although the receiving delivery does not capture payloads' => [new TrackingDecision(true, false, true, false), static function (array $r): array {
            \assert(\is_array($r['execution']));
            $r['execution']['payload'] = ['p' => 1];

            return $r;
        }];
        yield 'handler result although results are not captured' => [new TrackingDecision(true, true, false, false), static function (array $r): array {
            \assert(\is_array($r['execution']));
            $r['execution']['handlers'] = [['name' => 'H', 'status' => 'success', 'run_ms' => 1, 'result' => 'r']];

            return $r;
        }];
        yield 'execution block for an untracked delivery' => [TrackingDecision::untracked(), static fn (array $r): array => $r];
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $violate
     */
    #[DataProvider('policyViolations')]
    public function testReportsAgainstTheReceivingPolicyAreRejected(TrackingDecision $receiving, \Closure $violate): void
    {
        $pool = new ArrayAdapter();
        $channel = new ExecutionReportChannel($pool, 300, 300, 262_144, new Limits());
        $item = $pool->getItem(ExecutionReportChannel::key('d-q01'));
        $item->set($violate(self::validReport()));
        $pool->save($item);
        self::assertNull($channel->take('d-q01', $receiving));
        self::assertSame(1, $channel->rejected);
    }

    /**
     * @return array<mixed>
     */
    private static function validReport(): array
    {
        $decision = new TrackingDecision(true, true, true, false);
        $delivery = new DeliveryContext('d-q01', 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), 1, $decision);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\Message', 'async', Time::now(), null, 1, hrtime(true), $decision);
        $context->handlerStarted = true;
        $context->finishedAt = Time::now();
        $context->runMs = 2;
        $context->handlers = [['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null]];
        $delivery->execution = $context;
        $delivery->claimed = true;
        $delivery->handlerStarted = true;
        $delivery->executorPid = 4242;
        $report = ExecutionReport::fromDelivery($delivery, 262_144);
        \assert(null !== $report);

        return $report->toArray();
    }

    /**
     * @return array<mixed>
     */
    private static function deep(int $levels): array
    {
        $value = ['leaf'];
        for ($i = 0; $i < $levels; ++$i) {
            $value = [$value];
        }

        return $value;
    }
}

final class SerializeSpy
{
    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        ++ReportContractTest::$serializeCalls;

        return [];
    }
}
