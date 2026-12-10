<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Integration;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Vivace\MessengerInsightBundle\Metadata\MailerOptions;

/**
 * Native integrations as label and tag source, evaluated at the start of the execution from the
 * message itself; nothing is added to the transported envelope:
 *  - SendEmailMessage: subject and recipient count by default, addresses only with recipient_in_label; tag "mail"
 *    and validated "mail:<X-Tag>". The mail payload is never journalized (TrackingPolicy).
 *  - RunCommandMessage [tech-decisions/TD-105]: only the reliably determinable command name, i.e. a valid command name
 *    as the very
 *    first token of the input ("RunCommandMessage: app:import"); arguments, option values and tokens are never part
 *    of the label. Input starting with an option, a quote or anything else: constant fallback "RunCommandMessage"
 *    without input data. App-specific labels through the label resolvers (redacted and limited as every label).
 * Without the optional packages nothing happens.
 *
 * @internal
 */
final readonly class NativeMessageMetadata
{
    public function __construct(
        private MailerOptions $mailer = new MailerOptions(),
    ) {
    }

    public static function isMail(object $message): bool
    {
        return $message instanceof SendEmailMessage;
    }

    public function label(object $message): ?string
    {
        if ($message instanceof SendEmailMessage) {
            return $this->mailer->enabled ? $this->mailLabel($message) : null;
        }
        if ($message instanceof RunCommandMessage) {
            return null === ($name = self::commandName($message->input)) ? 'RunCommandMessage' : 'RunCommandMessage: '.$name;
        }

        return null;
    }

    /**
     * The console application resolves the first argument as command name; when the input starts with a plain
     * command-name token it is that argument without needing the input definition. Everything else is not reliable.
     */
    public static function commandName(string $input): ?string
    {
        return 1 === preg_match('/^\s*([A-Za-z0-9][A-Za-z0-9_.-]{0,99}(?::[A-Za-z0-9_.-]{1,100}){0,9})(?:\s|$)/', $input, $match) ? $match[1] : null;
    }

    /**
     * @return list<string> unvalidated candidates
     */
    public function tags(object $message): array
    {
        if (!$message instanceof SendEmailMessage || !$this->mailer->enabled) {
            return [];
        }
        $tags = ['mail'];
        $email = $message->getMessage();
        if ($email instanceof Email) {
            foreach ($email->getHeaders()->all('X-Tag') as $header) {
                if ($header instanceof \Symfony\Component\Mime\Header\HeaderInterface) {
                    $tags[] = 'mail:'.trim($header->getBodyAsString());
                }
            }
        }

        return $tags;
    }

    private function mailLabel(SendEmailMessage $message): ?string
    {
        $email = $message->getMessage();
        $parts = [];
        $recipients = [];
        if (null !== $envelope = $message->getEnvelope()) {
            $recipients = $envelope->getRecipients();
        } elseif ($email instanceof Email) {
            $recipients = [...$email->getTo(), ...$email->getCc(), ...$email->getBcc()];
        }
        if ($this->mailer->subjectInLabel && $email instanceof Email && null !== $email->getSubject()) {
            $parts[] = $email->getSubject();
        }
        if ($this->mailer->recipientCountInLabel) {
            $parts[] = \sprintf('(%d %s)', \count($recipients), 1 === \count($recipients) ? 'recipient' : 'recipients');
        }
        if ($this->mailer->recipientInLabel && [] !== $recipients) {
            $parts[] = 'to: '.implode(', ', array_map(static fn (Address $address): string => $address->getAddress(), $recipients));
        }

        return [] === $parts ? null : implode(' ', $parts);
    }
}
