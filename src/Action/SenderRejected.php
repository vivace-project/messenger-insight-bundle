<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Action;

/**
 * Thrown by the sender guard before the first send of an administrative dispatch whose selected sender list is not
 * completely safe [tech-decisions/TD-050]: no sender was called.
 *
 * @internal
 */
final class SenderRejected extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Messenger Insight refused the senders of an administrative dispatch: '.$reason.'.');
    }
}
