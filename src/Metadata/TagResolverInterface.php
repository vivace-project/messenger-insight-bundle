<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Metadata;

use Symfony\Component\Messenger\Envelope;

/**
 * Individual tag source, registered with the service tag "vivace_messenger_insight.tag_resolver"
 * (autoconfigured, attribute "priority"). Errors are isolated.
 */
interface TagResolverInterface
{
    /**
     * @return iterable<string>
     */
    public function resolve(Envelope $envelope): iterable;
}
