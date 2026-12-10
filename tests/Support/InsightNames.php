<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Vivace\MessengerInsightBundle\Stamp\LabelStamp;

/**
 * Names of the bundle derived from its classes: the checks of the tests follow a change of the vendor or bundle name.
 * A fixed partial name would let a check "contains no Insight stamp" pass without checking anything after a rename.
 */
final class InsightNames
{
    /** namespace of the stamp classes, as serialized envelopes and stamp headers carry it */
    public static function stampNamespace(): string
    {
        return substr(LabelStamp::class, 0, (int) strrpos(LabelStamp::class, '\\'));
    }
}
