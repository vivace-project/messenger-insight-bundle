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
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Defense in depth: the native service reset clears every frame and deferred context that a
 * broken processing left behind, and counts it; a clean reset counts nothing.
 */
final class ContextStoreTest extends TestCase
{
    public function testResetClearsLeftoversAndCountsThem(): void
    {
        $store = new ContextStore();
        $store->enter([]);
        $depth = $store->enter([]);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::DirectSync, 'App\\M', null, null, null, $depth, hrtime(true), new TrackingDecision(true, false, false, false));
        $store->defer(1, $context, null, null);
        self::assertSame(2, $store->activeFrames());
        self::assertSame(1, $store->pendingDeferred());
        $store->reset();
        self::assertSame(0, $store->depth());
        self::assertSame(0, $store->pendingDeferred());
        self::assertSame(1, $store->resetsWithLeftovers);
        $store->reset();
        self::assertSame(1, $store->resetsWithLeftovers, 'a clean reset counts nothing');
    }

    /**
     * Leaving a frame also drops the deferred completions registered for the inner frame,
     * otherwise they would leak into a later dispatch at the same depth.
     */
    public function testLeaveDropsTheDeferredCompletionsOfTheInnerFrame(): void
    {
        $store = new ContextStore();
        $outer = $store->enter([]);
        $inner = $store->enter([]);
        $decision = new TrackingDecision(true, false, false, false);
        $context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), null, DispatchKind::DirectSync, 'App\\Child', null, null, null, 2, hrtime(true), $decision);
        $store->defer($inner, $context, null, null);
        self::assertSame(1, $store->pendingDeferred(), 'precondition');
        $store->leave($outer);
        self::assertSame(0, $store->pendingDeferred());
    }

    public function testLeaveRemovesTheFrameAndEveryInnerFrame(): void
    {
        $store = new ContextStore();
        $outer = $store->enter([]);
        $store->enter([]);
        $store->enter([]);
        $store->leave($outer);
        self::assertSame(0, $store->activeFrames());
    }
}
