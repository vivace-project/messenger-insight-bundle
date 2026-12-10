<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Doctrine\DBAL\Connection;

/**
 * An application-specific DBAL wrapper class on an explicit journal connection (e.g. a reconnecting
 * wrapper). Behavior unchanged; only used to check how such a configuration is treated.
 */
class WrapperConnection extends Connection
{
}
