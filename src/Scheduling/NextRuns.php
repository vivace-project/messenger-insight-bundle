<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\ExcludeTimeOfDayTrigger;
use Symfony\Component\Scheduler\Trigger\ExcludeTimeTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * Next regular run dates of a native trigger, computed with the native getNextRunDate() on an isolated deep copy
 * (the trigger of the worker is never changed) [tech-decisions/TD-069].
 *
 * Only native triggers whose semantics are known are computed: cron, periodical with a known anchor, and the native
 * jitter and exclusion decorators around them. Periodical triggers without an anchor (the native trigger sets it on
 * its first run), callback and own triggers are unknown; no own cron or DST engine. Jitter is shown as a span: the
 * dates without jitter plus the maximum delay. The dates keep the time zone of the trigger (offset shown); native DST
 * double and replacement dates stay as they are. The next dates are neither the native catch-up queue nor a guarantee.
 *
 * @internal
 */
final class NextRuns
{
    public const string COMPUTED = 'computed';
    public const string COMPUTED_WITHOUT_JITTER = 'computed_without_jitter';
    public const string UNKNOWN = 'unknown';

    /**
     * @return array{state: string, reason: ?string, dates: list<\DateTimeImmutable>, jitter_seconds: ?int}
     */
    public static function compute(TriggerInterface $trigger, \DateTimeImmutable $from, int $count): array
    {
        $jitter = null;
        $base = $trigger;
        if ($trigger instanceof JitterTrigger) {
            $jitter = self::property($trigger, JitterTrigger::class, 'maxSeconds');
            $base = $trigger->inner();
        }
        $reason = self::unsupported($base);
        if (null !== $reason) {
            return ['state' => self::UNKNOWN, 'reason' => $reason, 'dates' => [], 'jitter_seconds' => \is_int($jitter) ? $jitter : null];
        }
        try {
            $copy = unserialize(serialize($base)); // isolated: no state of the worker's trigger is touched
            if (!$copy instanceof TriggerInterface) {
                return ['state' => self::UNKNOWN, 'reason' => 'not_copyable', 'dates' => [], 'jitter_seconds' => null];
            }
            $dates = [];
            $run = $from;
            while (\count($dates) < $count && null !== ($next = $copy->getNextRunDate($run)) && $next > $run) {
                $dates[] = $next;
                $run = $next;
            }
        } catch (\Throwable) {
            return ['state' => self::UNKNOWN, 'reason' => 'not_computable', 'dates' => [], 'jitter_seconds' => null];
        }

        return ['state' => \is_int($jitter) ? self::COMPUTED_WITHOUT_JITTER : self::COMPUTED, 'reason' => null, 'dates' => $dates, 'jitter_seconds' => \is_int($jitter) ? $jitter : null];
    }

    /**
     * Time zone of a cron trigger, when readable.
     */
    public static function timezone(TriggerInterface $trigger): ?string
    {
        $base = $trigger;
        while ($base instanceof AbstractDecoratedTrigger) {
            $base = $base->inner();
        }
        if (!$base instanceof CronExpressionTrigger) {
            return null;
        }
        $zone = self::property($base, CronExpressionTrigger::class, 'timezone');

        return \is_string($zone) && '' !== $zone ? $zone : null;
    }

    private static function unsupported(TriggerInterface $trigger): ?string
    {
        $inner = $trigger;
        while ($inner instanceof ExcludeTimeTrigger || $inner instanceof ExcludeTimeOfDayTrigger) {
            $inner = $inner->inner(); // a jitter below another decorator stays unsupported (random dates)
        }

        return match (true) {
            $inner instanceof CronExpressionTrigger => null,
            $inner instanceof PeriodicalTrigger => null === self::property($inner, PeriodicalTrigger::class, 'from') ? 'periodic_without_anchor' : null,
            default => 'unsupported_trigger',
        };
    }

    /**
     * Defensive read of a native private property; null when the structure is unknown.
     *
     * @param class-string $class
     */
    private static function property(object $object, string $class, string $name): mixed
    {
        try {
            $property = new \ReflectionProperty($class, $name);

            return $property->isInitialized($object) ? $property->getValue($object) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
