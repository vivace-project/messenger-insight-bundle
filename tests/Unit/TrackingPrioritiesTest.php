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
use Symfony\Component\Messenger\Envelope;
use Vivace\MessengerInsightBundle\Attribute\CapturePayload;
use Vivace\MessengerInsightBundle\Attribute\Tracked;
use Vivace\MessengerInsightBundle\Attribute\Untracked;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;
use Vivace\MessengerInsightBundle\Stamp\UntrackedStamp;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\TrackingPolicy;

#[Untracked]
class P112UntrackedParent
{
}

#[Tracked]
final class P112TrackedChildOfUntracked extends P112UntrackedParent
{
}

final class P112PlainChildOfUntracked extends P112UntrackedParent
{
}

#[Untracked]
interface P112UntrackedInterface
{
}

#[Tracked]
final class P112TrackedImplementsUntracked implements P112UntrackedInterface
{
}

#[Tracked]
#[Untracked]
final class P112ConflictOnConcrete
{
}

#[Untracked(onlyWithoutHandler: true)]
#[Tracked]
final class P112ConditionalAndTrackedOnConcrete
{
}

#[Tracked]
class P112TrackedParent
{
}

#[Untracked]
final class P112UntrackedChildOfTracked extends P112TrackedParent
{
}

#[Untracked(onlyWithoutHandler: true)]
class P112ConditionalParent
{
}

#[Tracked]
interface P112TrackedInterface
{
}

final class P112ConditionalParentAndTrackedInterface extends P112ConditionalParent implements P112TrackedInterface
{
}

#[Tracked(sync: false)]
class P112AsyncParent
{
}

#[Tracked(sync: true)]
interface P112SyncInterface
{
}

final class P112MultipleInheritedTracked extends P112AsyncParent implements P112SyncInterface
{
}

final class P112ExcludedButTrackedByAttribute extends P112TrackedParent
{
}

#[CapturePayload(false)]
class P112NoPayloadParent
{
}

#[CapturePayload]
final class P112PayloadChild extends P112NoPayloadParent
{
}

#[\Vivace\MessengerInsightBundle\Attribute\CaptureHandlerResults(false)]
class P112NoResultsParent
{
}

#[\Vivace\MessengerInsightBundle\Attribute\CaptureHandlerResults]
final class P112ResultsChild extends P112NoResultsParent
{
}

#[Untracked(onlyWithoutHandler: true)]
interface P112ConditionalInterface
{
}

// inherited level: full #[Untracked] at the parent (visited first), conditional one at an interface (visited later)
final class P112FullThenConditional extends P112UntrackedParent implements P112ConditionalInterface
{
}

/**
 * Tracking priorities: kill switch > explicit dispatch stamps > attributes of the concrete message class >
 * inherited attributes (parents and interfaces) > global configuration (incl. exclude). Within one level Untracked
 * wins; a full Untracked wins over a conditional onlyWithoutHandler regardless of order; a Tracked that does not apply
 * to the dispatch kind (sync: false on a synchronous dispatch) decides nothing. Capture priorities stay separate: an
 * explicit false wins regardless of the source.
 */
final class TrackingPrioritiesTest extends TestCase
{
    /**
     * @return iterable<string, array{object, list<\Symfony\Component\Messenger\Stamp\StampInterface>, DispatchKind, bool, bool}>
     */
    public static function decisions(): iterable
    {
        $w = DispatchKind::Worker;
        // [message, stamps, kind, expected tracked, expected onlyWithoutHandler]
        yield 'Tracked on the concrete class overrides an inherited Untracked (parent)' => [new P112TrackedChildOfUntracked(), [], $w, true, false];
        yield 'Tracked on the concrete class overrides an inherited Untracked (interface)' => [new P112TrackedImplementsUntracked(), [], $w, true, false];
        yield 'inherited Untracked without concrete attribute' => [new P112PlainChildOfUntracked(), [], $w, false, false];
        yield 'Untracked wins on the same level (concrete)' => [new P112ConflictOnConcrete(), [], $w, false, false];
        yield 'conditional Untracked wins over Tracked on the same level' => [new P112ConditionalAndTrackedOnConcrete(), [], $w, true, true];
        yield 'concrete Untracked overrides an inherited Tracked' => [new P112UntrackedChildOfTracked(), [], $w, false, false];
        yield 'conditional and Tracked on the inherited level (parent and interface)' => [new P112ConditionalParentAndTrackedInterface(), [], $w, true, true];
        yield 'TrackedStamp overrides a concrete Untracked' => [new P112ConflictOnConcrete(), [new TrackedStamp()], $w, true, false];
        yield 'UntrackedStamp overrides a concrete Tracked' => [new P112TrackedChildOfUntracked(), [new UntrackedStamp()], $w, false, false];
        yield 'full UntrackedStamp wins over conditional stamps in any order' => [new P112TrackedChildOfUntracked(), [new UntrackedStamp(onlyWithoutHandler: true), new UntrackedStamp(), new UntrackedStamp(onlyWithoutHandler: true)], $w, false, false];
        yield 'conditional stamp keeps a concrete Tracked with the condition' => [new P112TrackedChildOfUntracked(), [new UntrackedStamp(onlyWithoutHandler: true)], $w, true, true];
        yield 'concrete Tracked (async) does not decide a synchronous dispatch: inherited Untracked applies' => [new P112TrackedChildOfUntracked(), [], DispatchKind::DirectSync, false, false];
        yield 'several inherited Tracked: sync opt-in of any of them (order independent)' => [new P112MultipleInheritedTracked(), [], DispatchKind::DirectSync, true, false];
        yield 'full (parent) and conditional (interface) Untracked on the inherited level: the full one wins regardless of order' => [new P112FullThenConditional(), [], $w, false, false];
    }

    /**
     * @param list<\Symfony\Component\Messenger\Stamp\StampInterface> $stamps
     */
    #[DataProvider('decisions')]
    public function testTrackingDecision(object $message, array $stamps, DispatchKind $kind, bool $tracked, bool $onlyWithoutHandler): void
    {
        $decision = (new TrackingPolicy(sync: false))->decide(new Envelope($message, $stamps), $kind);
        self::assertSame([$tracked, $onlyWithoutHandler], [$decision->tracked, $decision->onlyWithoutHandler]);
    }

    public function testGlobalExcludeIsTheLowestLevel(): void
    {
        $policy = new TrackingPolicy(exclude: [P112TrackedParent::class, P112PlainChildOfUntracked::class]);
        self::assertTrue($policy->decide(new Envelope(new P112ExcludedButTrackedByAttribute()), DispatchKind::Worker)->tracked, 'inherited Tracked (level 4) before exclude (level 5)');
        self::assertFalse($policy->decide(new Envelope(new P112PlainChildOfUntracked()), DispatchKind::Worker)->tracked);
        $conditional = new TrackingPolicy(exclude: [P112ConditionalParent::class]);
        self::assertFalse($conditional->decide(new Envelope(new class extends P112ConditionalParent {}), DispatchKind::Worker)->tracked, 'full exclusion by configuration wins over an inherited conditional Untracked');
    }

    public function testExplicitCaptureFalseWinsRegardlessOfTheLevel(): void
    {
        $policy = new TrackingPolicy(capturePayload: true);
        self::assertFalse($policy->decide(new Envelope(new P112PayloadChild()), DispatchKind::Worker)->capturePayload, 'inherited false beats concrete true (capture priorities separate)');
        self::assertFalse($policy->decide(new Envelope(new P112PayloadChild(), [new CapturePayloadStamp(true)]), DispatchKind::Worker)->capturePayload);
        $results = new TrackingPolicy(captureHandlerResults: true);
        self::assertFalse($results->decide(new Envelope(new P112ResultsChild()), DispatchKind::Worker)->captureHandlerResults, 'inherited result false beats concrete true');
    }
}
