<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;

/**
 * Local, NonSendable link from the handler envelope of a synchronous execution to its context [tech-decisions/TD-036].
 * Never
 * transported, no public API.
 *
 * @internal
 */
final readonly class ExecutionContextStamp implements NonSendableStampInterface, InsightStampInterface
{
    public function __construct(
        public ExecutionContext $context,
    ) {
    }
}
