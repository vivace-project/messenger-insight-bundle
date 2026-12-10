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
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Retention\Duration;
use Vivace\MessengerInsightBundle\Retention\InvalidPruneRequest;
use Vivace\MessengerInsightBundle\Retention\PruneRequest;
use Vivace\MessengerInsightBundle\Retention\PruneScope;

/**
 * Prune options: durations (a month is 30 days, minutes are "min"), the minimum age, value bounds and contradicting
 * options are rejected before a run; an execution filter or --older-than never extends a run to the audit entries;
 * which runs are manual deletions.
 *
 * Proves [test-plan/TM-78]
 */
final class PruneRequestTest extends TestCase
{
    public function testDurations(): void
    {
        self::assertSame([15, 300, 7200, 1209600, 1209600, 7776000], [Duration::seconds('15s'), Duration::seconds('5min'), Duration::seconds('2h'), Duration::seconds('14d'), Duration::seconds('2w'), Duration::seconds('3m')]);
        foreach (['', '5', '5 d', '-1d', '1y', '1.5d', '5M', "5d\n", '1234567890d'] as $invalid) {
            self::assertNull(Duration::seconds($invalid), $invalid);
        }
    }

    public function testInvalidAndContradictingOptionsAreRejected(): void
    {
        $cases = [
            'older-than:below_minimum' => static fn () => new PruneRequest(3599),
            'older-than:out_of_range' => static fn () => new PruneRequest(PruneRequest::MAX_AGE + 1),
            'class:invalid_value' => static fn () => new PruneRequest(classes: ['']),
            'transport:invalid_value' => static fn () => new PruneRequest(transports: [str_repeat('t', 65)]),
            'application-version:invalid_value' => static fn () => new PruneRequest(applicationVersions: ["v\x00"]),
            'class:too_many_values' => static fn () => new PruneRequest(classes: array_map(static fn (int $i): string => 'C'.$i, range(1, 51))),
            'tag:invalid_tag' => static fn () => new PruneRequest(tags: ['a::b']),
            'not-tag:invalid_tag' => static fn () => new PruneRequest(notTags: ['Billing']),
            'not-tag:contradicting_options' => static fn () => new PruneRequest(tags: ['a'], notTags: ['a']),
            'keep-per-task:out_of_range' => static fn () => new PruneRequest(keepPerTask: 0),
            'keep-per-task:contradicting_options' => static fn () => new PruneRequest(keepPerTask: 5, ignoreKeepPerTask: true),
            'orphans:contradicting_options' => static fn () => new PruneRequest(excludeSchedules: true, orphans: true),
            'batch-size:out_of_range' => static fn () => new PruneRequest(batchSize: 0),
            'max-runtime:out_of_range' => static fn () => new PruneRequest(maxRuntime: 3601),
            'audit-only:contradicting_options' => static fn () => new PruneRequest(outcomes: [Outcome::Failed], scope: PruneScope::Audit),
        ];
        foreach ($cases as $expected => $create) {
            try {
                $create();
                self::fail($expected.': accepted');
            } catch (InvalidPruneRequest $e) {
                self::assertSame($expected, $e->option.':'.$e->reason);
                self::assertStringNotContainsString('Billing', $e->getMessage(), 'no user input in the message');
            }
        }
    }

    public function testScopeAndManualDeletions(): void
    {
        $retention = new PruneRequest();
        self::assertSame([PruneScope::All, false], [$retention->effectiveScope(), $retention->isManual()]);
        self::assertSame([PruneScope::Executions, true], [($r = new PruneRequest(outcomes: [Outcome::Handled]))->effectiveScope(), $r->isManual()], 'an execution filter never deletes audit entries');
        self::assertSame([PruneScope::Executions, true], [($r = new PruneRequest(7200))->effectiveScope(), $r->isManual()]);
        self::assertSame([PruneScope::Audit, true], [($r = new PruneRequest(7200, scope: PruneScope::Audit))->effectiveScope(), $r->isManual()]);
        self::assertSame([PruneScope::Audit, false], [($r = new PruneRequest(scope: PruneScope::Audit))->effectiveScope(), $r->isManual()]);
        self::assertTrue((new PruneRequest(ignoreKeepPerTask: true))->isManual());
        self::assertSame([Outcome::Failed], (new PruneRequest(outcomes: [Outcome::Failed, Outcome::Failed]))->outcomes);
        self::assertSame(['scope' => 'executions', 'older_than' => 7200, 'dry_run' => true], (new PruneRequest(7200, dryRun: true))->summary());
    }
}
