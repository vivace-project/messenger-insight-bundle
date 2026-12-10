<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Vivace\MessengerInsightBundle\Action\ActionResult;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Retention\Duration;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Shared CLI conventions of the scheduler commands: exit code 0 success, 1 execution failure or partial result, 2
 * invalid input; --actor and --reason; durations 15s, 5min, 2h, 14d, 2w, 3m (month = 30 days); mutation result and
 * audit status shown separately.
 *
 * @internal
 */
final class ScheduleCommandSupport
{
    /** Refusals that mean an invalid input (unknown schedule or task, invalid value), not a failed execution. */
    private const array INVALID_INPUT = ['unknown_schedule', 'unknown_task', 'invalid_scope', 'resume_at_not_in_future', 'transport_override_not_allowed'];

    public static function context(InputInterface $input): ActionContext
    {
        $actor = $input->getOption('actor');
        $reason = $input->getOption('reason');
        $user = getenv('USER');

        return new ActionContext(
            \is_string($actor) && '' !== $actor ? $actor : 'cli:'.(\is_string($user) && '' !== $user ? $user : 'unknown'),
            ActionSource::Cli,
            \is_string($reason) && '' !== $reason ? $reason : null,
        );
    }

    /**
     * Seconds of a duration such as 15s, 5min, 2h, 14d, 2w or 3m; null when the value is no duration.
     */
    public static function duration(string $value): ?int
    {
        return Duration::seconds($value);
    }

    /**
     * End of a pause: a duration from now or a point in time (ISO 8601 or another strtotime() form, UTC unless a time
     * zone is given).
     */
    public static function until(string $value): ?\DateTimeImmutable
    {
        $seconds = self::duration($value);
        if (null !== $seconds) {
            return Time::now()->modify('+'.$seconds.' seconds');
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function exitCode(ActionResult $result): int
    {
        return match (true) {
            ActionStatus::Success === $result->status => Command::SUCCESS,
            \in_array($result->reason, self::INVALID_INPUT, true) => Command::INVALID,
            default => Command::FAILURE,
        };
    }

    /**
     * Printable form of a detail value; null for nested structures.
     */
    public static function text(mixed $value): ?string
    {
        if (null === $value) {
            return '-';
        }
        if (\is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (\is_int($value) || \is_float($value) || \is_string($value)) {
            return (string) $value;
        }
        if (\is_array($value) && array_is_list($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (!\is_int($item) && !\is_float($item) && !\is_string($item)) {
                    return null;
                }
                $parts[] = (string) $item;
            }

            return implode(', ', $parts);
        }

        return null;
    }

    /**
     * The confirmation of an administrative change [tech-decisions/TD-122]: asked in an interactive terminal (default no);
     * with --no-interaction (or without a terminal) the change runs as requested, deliberately.
     */
    public static function confirmed(InputInterface $input, OutputInterface $output, string $question): bool
    {
        if (!$input->isInteractive()) {
            return true;
        }
        if ((new SymfonyStyle($input, $output))->confirm($question, false)) {
            return true;
        }
        $output->writeln('aborted, nothing was changed');

        return false;
    }

    public static function print(OutputInterface $output, string $action, ActionResult $result): void
    {
        $output->writeln(\sprintf('%s: %s (%s)', $action, $result->status->value, $result->reason));
        if (null !== $result->actionId) {
            $output->writeln(\sprintf('audit: %s (%s)', $result->auditStatus ?? 'none', $result->actionId));
        }
        if ($result->duplicatePossible) {
            $output->writeln('duplicate possible: the outcome is not confirmed; nothing is repeated automatically');
        }
        foreach ($result->details as $key => $value) {
            $text = self::text($value);
            if (null !== $text) {
                $output->writeln(\sprintf('%s: %s', $key, $text));
            }
        }
    }
}
