<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Diagnostics;

/**
 * The only message the doctor ever serializes: encoded and decoded in memory to probe a transport serializer, never
 * dispatched, sent, handled or journalized.
 *
 * @internal
 */
final class DoctorProbe
{
    public function __construct(public string $value = 'messenger-insight-doctor-probe')
    {
    }
}
