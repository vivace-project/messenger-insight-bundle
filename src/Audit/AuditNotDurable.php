<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Audit;

/**
 * The initial audit entry cannot be stored durably and independently (open transaction on the audit connection): the
 * action must not begin.
 *
 * @internal
 */
final class AuditNotDurable extends \RuntimeException
{
}
