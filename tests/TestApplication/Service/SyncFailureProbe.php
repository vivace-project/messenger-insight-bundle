<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

/**
 * Test-internal: the exact exception instance the sync handler threw, to check exception identity.
 */
final class SyncFailureProbe
{
    public static ?\RuntimeException $last = null;
}
