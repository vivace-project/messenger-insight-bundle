<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Mime\Email;
use Vivace\MessengerInsightBundle\Attribute\CaptureHandlerResults;
use Vivace\MessengerInsightBundle\Attribute\CapturePayload;
use Vivace\MessengerInsightBundle\Attribute\Tracked;
use Vivace\MessengerInsightBundle\Attribute\Untracked;
use Vivace\MessengerInsightBundle\Stamp\CaptureHandlerResultsStamp;
use Vivace\MessengerInsightBundle\Stamp\CapturePayloadStamp;
use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;
use Vivace\MessengerInsightBundle\Stamp\UntrackedStamp;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\TrackingPolicy;

interface PolicyMarker
{
}
final class PlainMessage
{
}
#[Untracked]
final class UntrackedMessage
{
}
#[Untracked(onlyWithoutHandler: true)]
final class OnlyWithoutHandlerMessage
{
}
#[Tracked(sync: true)]
final class SyncOptInMessage
{
}
#[Tracked]
#[Untracked]
final class ConflictingMessage
{
}
#[CapturePayload]
#[CaptureHandlerResults(false)]
class CaptureParent
{
}
final class CaptureChild extends CaptureParent
{
}

#[CapturePayload(false)]
#[CaptureHandlerResults(false)]
final class CaptureOffMessage
{
}
#[Untracked]
interface UntrackedInterface
{
}
final class ImplementsUntracked implements UntrackedInterface
{
}
final class ExcludedByConfig implements PolicyMarker
{
}

/**
 * Tracking and capture priorities.
 *
 * Proves [test-plan/TM-01]
 */
final class TrackingPolicyTest extends TestCase
{
    /**
     * Within the stamp level a full exclusion is never lifted by a weaker conditional stamp, in any order.
     */
    /**
     * An explicit attribute false wins over a dispatch stamp true (rank 3, explicit
     * non-release wins regardless of the source), also against a configuration default true.
     */
    public function testExplicitAttributeFalseWinsOverATrueStamp(): void
    {
        $policy = new TrackingPolicy(capturePayload: true, captureHandlerResults: true);
        $decision = $policy->decide(new Envelope(new CaptureOffMessage(), [new CapturePayloadStamp(true), new CaptureHandlerResultsStamp(true)]), DispatchKind::Worker);
        self::assertTrue($decision->tracked, 'precondition: tracked');
        self::assertFalse($decision->capturePayload, 'attribute false wins over stamp true');
        self::assertFalse($decision->captureHandlerResults, 'attribute false wins over stamp true');
    }

    public function testFullUntrackedStampWinsOverAConditionalOne(): void
    {
        $policy = new TrackingPolicy();
        foreach ([[new UntrackedStamp(), new UntrackedStamp(onlyWithoutHandler: true)], [new UntrackedStamp(onlyWithoutHandler: true), new UntrackedStamp()]] as $stamps) {
            $decision = $policy->decide(new Envelope(new PlainMessage(), $stamps), DispatchKind::Worker);
            self::assertFalse($decision->tracked, 'full exclusion kept');
        }
        $conditional = $policy->decide(new Envelope(new PlainMessage(), [new UntrackedStamp(onlyWithoutHandler: true), new UntrackedStamp(onlyWithoutHandler: true)]), DispatchKind::Worker);
        self::assertTrue($conditional->tracked);
        self::assertTrue($conditional->onlyWithoutHandler);
    }

    public function testDefaultsAsyncOnSyncOff(): void
    {
        $policy = new TrackingPolicy();
        self::assertTrue($policy->decide(new Envelope(new PlainMessage()), DispatchKind::Worker)->tracked, 'ordinary async messages must not be excluded');
        self::assertFalse($policy->decide(new Envelope(new PlainMessage()), DispatchKind::DirectSync)->tracked);
        self::assertFalse($policy->decide(new Envelope(new PlainMessage()), DispatchKind::SyncTransport)->tracked);
    }

    public function testSyncOptInByAttributeOrStamp(): void
    {
        $policy = new TrackingPolicy();
        self::assertTrue($policy->decide(new Envelope(new SyncOptInMessage()), DispatchKind::DirectSync)->tracked);
        self::assertTrue($policy->decide(new Envelope(new PlainMessage(), [new TrackedStamp(sync: true)]), DispatchKind::DirectSync)->tracked);
        self::assertFalse($policy->decide(new Envelope(new PlainMessage(), [new TrackedStamp()]), DispatchKind::DirectSync)->tracked, 'TrackedStamp without sync is no sync opt-in');
        self::assertTrue((new TrackingPolicy(sync: true))->decide(new Envelope(new PlainMessage()), DispatchKind::DirectSync)->tracked);
    }

    public function testStampBeforeAttributeBeforeConfiguration(): void
    {
        $policy = new TrackingPolicy(exclude: [PolicyMarker::class]);
        self::assertFalse($policy->decide(new Envelope(new UntrackedMessage()), DispatchKind::Worker)->tracked);
        self::assertTrue($policy->decide(new Envelope(new UntrackedMessage(), [new TrackedStamp()]), DispatchKind::Worker)->tracked, 'stamp beats attribute');
        self::assertFalse($policy->decide(new Envelope(new SyncOptInMessage(), [new UntrackedStamp()]), DispatchKind::DirectSync)->tracked);
        self::assertFalse($policy->decide(new Envelope(new ExcludedByConfig()), DispatchKind::Worker)->tracked, 'configured exclusion by interface');
        self::assertTrue($policy->decide(new Envelope(new ExcludedByConfig(), [new TrackedStamp()]), DispatchKind::Worker)->tracked, 'stamp beats configuration');
        self::assertFalse($policy->decide(new Envelope(new ImplementsUntracked()), DispatchKind::Worker)->tracked, 'attribute on an interface');
        self::assertFalse((new TrackingPolicy(async: false))->decide(new Envelope(new PlainMessage()), DispatchKind::Worker)->tracked);
        self::assertTrue((new TrackingPolicy(async: false))->decide(new Envelope(new PlainMessage(), [new TrackedStamp()]), DispatchKind::Worker)->tracked);
    }

    public function testUntrackedWinsOnTheSameLevel(): void
    {
        $policy = new TrackingPolicy();
        self::assertFalse($policy->decide(new Envelope(new ConflictingMessage()), DispatchKind::Worker)->tracked);
        self::assertFalse($policy->decide(new Envelope(new PlainMessage(), [new TrackedStamp(), new UntrackedStamp()]), DispatchKind::Worker)->tracked);
    }

    public function testOnlyWithoutHandlerKeepsNormalTracking(): void
    {
        $decision = (new TrackingPolicy())->decide(new Envelope(new OnlyWithoutHandlerMessage()), DispatchKind::Worker);
        self::assertTrue($decision->tracked, 'onlyWithoutHandler excludes only on a positively determined missing handler');
        self::assertTrue($decision->onlyWithoutHandler);
        $decision = (new TrackingPolicy())->decide(new Envelope(new PlainMessage(), [new UntrackedStamp(onlyWithoutHandler: true)]), DispatchKind::Worker);
        self::assertTrue($decision->tracked);
        self::assertTrue($decision->onlyWithoutHandler);
    }

    public function testCapturePrioritiesAndExplicitFalseWins(): void
    {
        $policy = new TrackingPolicy(capturePayload: false, captureHandlerResults: true);
        $decision = $policy->decide(new Envelope(new CaptureChild()), DispatchKind::Worker);
        self::assertTrue($decision->capturePayload, 'attribute inherited from the parent');
        self::assertFalse($decision->captureHandlerResults, 'explicit false wins over the global default');
        self::assertFalse($policy->decide(new Envelope(new CaptureChild(), [new CapturePayloadStamp(false)]), DispatchKind::Worker)->capturePayload);
        self::assertTrue($policy->decide(new Envelope(new PlainMessage(), [new CapturePayloadStamp()]), DispatchKind::Worker)->capturePayload);
        self::assertTrue($policy->decide(new Envelope(new PlainMessage()), DispatchKind::Worker)->captureHandlerResults);
    }

    public function testMailPayloadIsNeverCaptured(): void
    {
        $policy = new TrackingPolicy(capturePayload: true);
        $mail = new SendEmailMessage((new Email())->from('a@example.org')->to('b@example.org')->subject('Hi')->text('x'));
        $decision = $policy->decide(new Envelope($mail, [new CapturePayloadStamp()]), DispatchKind::Worker);
        self::assertTrue($decision->tracked);
        self::assertFalse($decision->capturePayload, 'not overridable (rank 2)');
    }

    public function testRedispatchWrapperIsNoBusinessExecution(): void
    {
        $decision = (new TrackingPolicy())->decide(new Envelope(new RedispatchMessage(new PlainMessage(), 'async')), DispatchKind::Worker);
        self::assertFalse($decision->tracked);
    }

    public function testTraceOnlyWhenTrackingIsPossibleAndAutoTraceIsOn(): void
    {
        self::assertTrue((new TrackingPolicy())->wantsTrace(new Envelope(new PlainMessage())));
        self::assertFalse((new TrackingPolicy())->wantsTrace(new Envelope(new UntrackedMessage())));
        self::assertFalse((new TrackingPolicy(autoTrace: false))->wantsTrace(new Envelope(new PlainMessage())));
    }
}
