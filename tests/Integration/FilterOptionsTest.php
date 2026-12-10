<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Vivace\MessengerInsightBundle\Read\FilterOptions;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * Suggestions of the execution filter from one grouped pass: values of the last 24 hours only, distinct and sorted per
 * dimension, empty and missing values left out, at most 200 per dimension.
 *
 * Proves [test-plan/TM-65]
 */
final class FilterOptionsTest extends InsightTestCase
{
    use JournalRows;

    public function testSuggestionsOfTheLast24HoursSortedDistinctAndBounded(): void
    {
        $this->bootApp(['backend' => true]);
        $now = new \DateTimeImmutable();
        $this->record($now->modify('-1 hour'), messageClass: 'App\\B', transport: 'orders', version: '2.0');
        $this->record($now->modify('-2 hours'), messageClass: 'App\\A', transport: 'async', version: '2.0');
        $this->record($now->modify('-3 hours'), messageClass: 'App\\A', transport: ''); // synchronous: no transport, no version
        $this->record($now->modify('-25 hours'), messageClass: 'App\\Old', transport: 'legacy', version: '1.0');
        for ($i = 0; $i < 205; ++$i) {
            $this->record($now->modify('-30 minutes'), messageClass: \sprintf('App\\Many%03d', $i), transport: 'async');
        }

        $options = $this->service('mi_test.read.filter_options');
        \assert($options instanceof FilterOptions);
        $all = $options->all();

        self::assertSame(['class', 'transport', 'bus', 'version', 'schedule'], array_keys($all));
        self::assertCount(FilterOptions::LIMIT, $all['class'], 'at most 200 per dimension');
        self::assertSame(['App\\A', 'App\\B', 'App\\Many000'], \array_slice($all['class'], 0, 3), 'distinct and sorted');
        self::assertNotContains('App\\Old', $all['class'], 'older than 24 hours');
        self::assertSame(['async', 'orders'], $all['transport'], 'no empty value for the synchronous execution, no old transport');
        self::assertSame(['2.0'], $all['version']);
        self::assertSame([], $all['schedule']);
    }
}
