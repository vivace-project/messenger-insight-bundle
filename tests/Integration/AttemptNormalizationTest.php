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
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PlainSyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\HandlerEnvelopeProbe;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;

/**
 * The handler envelope of a tracked execution carries exactly one
 * authoritative AttemptStamp; accumulated stamps in transit are allowed; the last valid one counts; normalization
 * never increases the business attempt and leaves foreign stamps alone; untracked envelopes are not touched.
 */
final class AttemptNormalizationTest extends InsightTestCase
{
    public function testAccumulatedStampsAreNormalizedAtTheSource(): void
    {
        $this->bootApp();
        // transit accumulation after raw exceptions, plus an invalid stamp of a broken producer
        $this->bus()->dispatch(new Envelope(new AsyncMessage('acc-1'), [new AttemptStamp(1), new AttemptStamp(2), new AttemptStamp(0)]));
        $this->consume(['async'], 1);
        $rows = $this->executions();
        self::assertSame([3], self::attempts($rows), 'last valid stamp (2) + 1');
        $probe = $this->service(HandlerEnvelopeProbe::class);
        \assert($probe instanceof HandlerEnvelopeProbe);
        self::assertSame([[3]], $probe->attemptStamps, 'exactly one AttemptStamp in the handler envelope');
        $store = $this->service('vivace_messenger_insight.context_store');
        \assert($store instanceof ContextStore);
        self::assertSame(0, $store->resetsWithLeftovers, 'native service reset finds no leftover frame');
    }

    public function testUntrackedEnvelopesAreNotNormalized(): void
    {
        $this->bootApp();
        $this->bus()->dispatch(new Envelope(new PlainSyncMessage('untracked'), [new AttemptStamp(1), new AttemptStamp(2)]));
        $probe = $this->service(HandlerEnvelopeProbe::class);
        \assert($probe instanceof HandlerEnvelopeProbe);
        self::assertSame([[1, 2]], $probe->attemptStamps, 'applies to tracked executions only');
        self::assertSame([], $this->executions());
    }
}
