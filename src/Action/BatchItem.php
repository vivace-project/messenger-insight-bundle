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
 * Result of one item of a batch [tech-decisions/TD-055]: the canonical native id and its action result (the audit
 * status is the
 * batch's).
 */
final readonly class BatchItem
{
    public function __construct(
        public string $id,
        public ActionResult $result,
    ) {
    }
}
