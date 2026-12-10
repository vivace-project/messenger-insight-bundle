<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\TypedMessage;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * A message with a serialized type name that the container loads as a resource (service loading with
 * autoconfiguration), so the native serializer can decode it.
 */
#[AsMessage(serializedTypeName: 'mi_test.typed_registered')]
final class RegisteredTypedMessage
{
    public function __construct(public string $id = '')
    {
    }
}
