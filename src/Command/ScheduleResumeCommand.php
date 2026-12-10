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
 * Resumes exactly the own scope (a schedule resume keeps task pauses), or deliberately every pause with --all (one
 * audit entry for the batch). Pauses of removed tasks or schedules stay resumable.
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight:schedule:resume', description: 'Resume a paused schedule or task (audited)')]
final class ScheduleResumeCommand extends Command
{
    use InvalidInputExitCode;

    public function __construct(private readonly PauseManager $pauses)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('schedule', InputArgument::OPTIONAL, 'Schedule name')
            ->addArgument('task', InputArgument::OPTIONAL, 'Task id (default: the schedule scope)')
            ->addOption('task', null, InputOption::VALUE_REQUIRED, 'Task id (alternative to the argument)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Resume every stored pause (deliberate batch action)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason (audit)')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor identifier (audit); default cli:<user>');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schedule = $input->getArgument('schedule');
        $all = true === $input->getOption('all');
        if ($all === \is_string($schedule)) {
            $output->writeln('<error>Name a schedule or use --all.</error>');

            return Command::INVALID;
        }
        try {
            $context = ScheduleCommandSupport::context($input);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::INVALID;
        }
        $task = $input->getOption('task') ?? $input->getArgument('task');
        $task = \is_string($task) && '' !== $task ? $task : null;
        if (!ScheduleCommandSupport::confirmed($input, $output, $all ? 'Resume every paused schedule and task?' : \sprintf('Resume %s%s?', $schedule, null === $task ? '' : ' task '.$task))) {
            return Command::FAILURE;
        }
        if ($all) {
            $result = $this->pauses->resumeAll($context);
            ScheduleCommandSupport::print($output, 'resume --all', $result);

            return ScheduleCommandSupport::exitCode($result);
        }
        $result = $this->pauses->resume($schedule, $task, $context);
        ScheduleCommandSupport::print($output, 'resume', $result);

        return ScheduleCommandSupport::exitCode($result);
    }
}
