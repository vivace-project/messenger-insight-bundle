<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;

/**
 * Pauses a schedule or one task through the same service as the backend (lock, audit-first, events). resume_at is
 * stored in UTC to the second, fractions rounded up. An active pause is updated (start and counters kept); after
 * expiry a new pause generation starts. Other processes see the change within the pause cache TTL.
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight:schedule:pause', description: 'Pause a schedule or a task (audited)')]
final class SchedulePauseCommand extends Command
{
    use InvalidInputExitCode;

    public function __construct(private readonly PauseManager $pauses)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('schedule', InputArgument::REQUIRED, 'Schedule name')
            ->addArgument('task', InputArgument::OPTIONAL, 'Task id (default: the whole schedule)')
            ->addOption('task', null, InputOption::VALUE_REQUIRED, 'Task id (alternative to the argument)')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'End of the pause: point in time (ISO 8601) or duration (15s, 5min, 2h, 14d, 2w, 3m)')
            ->addOption('duration', null, InputOption::VALUE_REQUIRED, 'End of the pause as duration (15s, 5min, 2h, 14d, 2w, 3m)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason (audit)')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor identifier (audit); default cli:<user>');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schedule = $input->getArgument('schedule');
        if (!\is_string($schedule)) {
            return Command::INVALID;
        }
        $task = $input->getOption('task') ?? $input->getArgument('task');
        $until = $input->getOption('until');
        $duration = $input->getOption('duration');
        if (null !== $until && null !== $duration) {
            $output->writeln('<error>Use either --until or --duration.</error>');

            return Command::INVALID;
        }
        $resumeAt = null;
        if (\is_string($duration)) {
            $seconds = ScheduleCommandSupport::duration($duration);
            if (null === $seconds) {
                $output->writeln('<error>Invalid duration.</error>');

                return Command::INVALID;
            }
            $resumeAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+'.$seconds.' seconds');
        } elseif (\is_string($until)) {
            $resumeAt = ScheduleCommandSupport::until($until);
            if (null === $resumeAt) {
                $output->writeln('<error>Invalid --until value.</error>');

                return Command::INVALID;
            }
        }
        try {
            $context = ScheduleCommandSupport::context($input);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::INVALID;
        }
        $task = \is_string($task) && '' !== $task ? $task : null;
        if (!ScheduleCommandSupport::confirmed($input, $output, \sprintf('Pause %s%s%s?', $schedule, null === $task ? '' : ' task '.$task, null === $resumeAt ? ' until it is resumed' : ' until '.$resumeAt->format('Y-m-d H:i:s').' UTC'))) {
            return Command::FAILURE;
        }
        $result = $this->pauses->pause($schedule, $task, $context, $resumeAt);
        ScheduleCommandSupport::print($output, 'pause', $result);

        return ScheduleCommandSupport::exitCode($result);
    }
}
