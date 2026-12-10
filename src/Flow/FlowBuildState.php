<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Flow;

/**
 * Working state of one FlowResolver::build() call (limits reached, visited nodes).
 *
 * @internal
 */
final class FlowBuildState
{
    public int $nodes = 0;
    public bool $nodeLimit = false;
    public bool $depthLimit = false;
    public int $cycles = 0;
    /** @var array<string, true> */
    public array $visited = [];
}
