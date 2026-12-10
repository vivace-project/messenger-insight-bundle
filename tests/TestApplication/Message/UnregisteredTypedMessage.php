<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * A message with a serialized type name in a directory the container does not load: it can be encoded under
 * its type name, but the native serializer cannot decode it.
 */
#[AsMessage(serializedTypeName: 'mi_test.typed_unregistered')]
final class UnregisteredTypedMessage
{
    public function __construct(public string $id = '')
    {
    }
}
