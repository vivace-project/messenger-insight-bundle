<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler;

/**
 * Process-local counters of the test schedules (getSchedule() calls, message factory and callback trigger
 * calls) and the native scheduler events seen by the application dispatcher.
 */
final class SchedulerProbe
{
    /** @var array<string, int> */
    public static array $getSchedule = [];
    public static int $factoryCalls = 0;
    public static int $callbackTriggerCalls = 0;
    /** @var list<string> */
    public static array $nativeEvents = [];
    public static ?int $failAfter = null;

    public static function reset(): void
    {
        self::$getSchedule = [];
        self::$factoryCalls = 0;
        self::$callbackTriggerCalls = 0;
        self::$nativeEvents = [];
        self::$failAfter = null;
    }
}
