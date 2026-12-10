<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Handler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Test-only handlers for the native mail and command messages (no mail sent, no command run), so that the
 * transport integration of the mail and command metadata can be journalized end to end.
 */
final class IntegrationMessageHandlers
{
    #[AsMessageHandler]
    public function mail(SendEmailMessage $message): string
    {
        return 'mail handled';
    }

    #[AsMessageHandler]
    public function command(RunCommandMessage $message): string
    {
        return 'command handled';
    }
}
