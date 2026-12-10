<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Inbox\InboxInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Vivace\MessengerInsightBundle\Flow\FlowResolver;
use Vivace\MessengerInsightBundle\Inbox\InboxDiagnostics;
use Vivace\MessengerInsightBundle\Inbox\ObservingInbox;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\DeliveryStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MaskingRedactor;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;
use Vivace\MessengerInsightBundle\Transport\InsightHeaderMapper;
use Vivace\MessengerInsightBundle\Transport\InsightStampStripper;
use Vivace\MessengerInsightBundle\Transport\StampPolicySerializer;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;
use Vivace\MessengerInsightBundle\Transport\TransportRedaction;

/**
 * Independent review, unit-level reproductions (kept as regression tests):
 *  - (P1): headers that are no array reach the policy serializer directly when no message type requires a
 *    signature (MessengerPass aliases the signing serializer): no TypeError may escape, the native decoding decides;
 *  - (P3): a duplicate of an untracked delivery is not counted as an unbound observation;
 *  - (P3): cycles are counted once, children of a cycle member are no cycle roots;
 *  - (P3): a valid and an invalid value of the same header are ambiguous;
 *  - (P3): only transportable Insight stamps count as removed.
 */
final class ReviewFindingsUnitTest extends TestCase
{
    public function testR2HeadersThatAreNoArrayLeaveTheDecisionToTheNativeDecoding(): void
    {
        foreach (['none', 'interop'] as $mode) {
            $inner = 'none' === $mode ? new PhpSerializer() : new InsightStampStripper(new PhpSerializer());
            try {
                (new StampPolicySerializer($inner, $mode))->decode(['body' => 'x', 'headers' => 'not an array']); // @phpstan-ignore argument.type (damaged transport data)
            } catch (\TypeError $e) {
                self::fail($mode.': '.$e->getMessage());
            } catch (\Throwable) {
                // a native decoding failure is the regular outcome
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testR8ADuplicateOfAnUntrackedDeliveryIsNotUnbound(): void
    {
        $inner = new class implements InboxInterface {
            public function record(string $consumer, string $messageId): bool
            {
                return false;
            }

            public function forget(string $consumer, string $messageId): void
            {
            }
        };
        $diagnostics = new InboxDiagnostics('active', ['orders']);
        (new ObservingInbox($inner, new ContextStore(), $diagnostics))->record('orders', 'id-1');
        self::assertSame([0, 1], [$diagnostics->unboundObservations, $diagnostics->withoutDelivery]);
    }

    public function testR9CyclesAreCountedOnceAndChildrenOfACycleAreNoCycleRoots(): void
    {
        $row = static fn (int $id, string $message, ?string $causation): array => ['id' => $id, 'execution_id' => 'e-'.$message, 'trace_id' => 't-'.$message, 'attempt' => 1, 'message_class' => 'App\M', 'label' => null, 'outcome' => 'handled', 'message_id' => $message, 'causation_id' => $causation, 'transport' => 'async'];
        $flow = (new FlowResolver(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])))->build([
            $row(1, 'd', 'a'), // child of a cycle member, journalized first
            $row(2, 'a', 'b'),
            $row(3, 'b', 'a'),
        ], null, null, false);
        self::assertSame(1, $flow->cycles, 'one cycle a <-> b');
        self::assertCount(1, $flow->roots, 'd hangs below a, it is no cycle root of its own');
        self::assertSame(3, $flow->nodes);
    }

    public function testR10AValidAndAnInvalidValueOfTheSameHeaderAreAmbiguous(): void
    {
        $diagnostics = new TransportDiagnostics();
        $redaction = new Redaction(new MaskingRedactor());
        $mapper = new InsightHeaderMapper('t', new TransportRedaction($redaction, new Limits(), $diagnostics), $diagnostics, new MetadataResolver($redaction, new Limits()), true);
        $stamps = $mapper->toStamps(['x-insight-trace-id' => '01a2383b-9688-7001-9477-401f8629b26a', 'X-Insight-Trace-Id' => str_repeat('a', 70)]);
        self::assertSame([], $stamps);
        self::assertArrayHasKey('conflicting_duplicates', $diagnostics->ignoredHeaders);
    }

    public function testR11OnlyTransportableInsightStampsCountAsRemoved(): void
    {
        $diagnostics = new TransportDiagnostics();
        $delivery = new DeliveryContext('d', 'q', 1, null, 1, new TrackingDecision(true, false, false, false));
        (new StampPolicySerializer(new PhpSerializer(), 'none', false, $diagnostics))->encode(new Envelope(new \stdClass(), [new DeliveryStamp($delivery), new TraceStamp('01a2383b-9688-7001-9477-401f8629b26a', null)]));
        self::assertSame(1, $diagnostics->stampsRemoved, 'the NonSendable delivery stamp never crosses a transport anyway');
    }
}
