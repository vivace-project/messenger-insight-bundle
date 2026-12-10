<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Test-internal instrumentation: counts the native service resets of the current process (kernel.reset via
 * autoconfiguration), so a probe can relate them to the deliveries the process has handled.
 */
final class ResetProbe implements ResetInterface
{
    public int $resets = 0;

    public function reset(): void
    {
        ++$this->resets;
    }
}
