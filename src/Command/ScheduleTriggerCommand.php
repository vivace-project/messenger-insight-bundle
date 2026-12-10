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
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;

/**
 * Triggers one task manually with the same rules as the backend: new run id, at most the configured number of
 * messages and nothing sent above it, complete routing check before the first send, asynchronous dispatch only, no
 * native scheduler events. "Triggered" means sent, not processed.
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight:schedule:trigger', description: 'Trigger a scheduler task manually (audited, asynchronous)')]
final class ScheduleTriggerCommand extends Command
{
    use InvalidInputExitCode;

    public function __construct(private readonly ?TaskTrigger $trigger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('schedule', InputArgument::REQUIRED, 'Schedule name')
            ->addOption('task', null, InputOption::VALUE_REQUIRED, 'Task id')
            ->addOption('transport', null, InputOption::VALUE_REQUIRED, 'Target transport override (only when released and allowed)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason (audit)')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor identifier (audit); default cli:<user>');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $task = $input->getOption('task');
        if (!\is_string($task) || '' === $task) {
            $output->writeln('<error>--task is required.</error>');

            return Command::INVALID;
        }
        if (null === $this->trigger) {
            $output->writeln('<error>Manual triggers are not available (transports.enabled: false).</error>');

            return Command::INVALID; // a configuration that does not allow the command: invalid configuration
        }
        try {
            $context = ScheduleCommandSupport::context($input);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::INVALID;
        }
        $transport = $input->getOption('transport');
        $schedule = $input->getArgument('schedule');
        if (!ScheduleCommandSupport::confirmed($input, $output, \sprintf('Trigger task %s of %s now? Its messages are dispatched once.', $task, \is_string($schedule) ? $schedule : ''))) {
            return Command::FAILURE;
        }
        $result = $this->trigger->trigger(\is_string($schedule) ? $schedule : '', $task, $context, \is_string($transport) && '' !== $transport ? $transport : null);
        ScheduleCommandSupport::print($output, 'trigger', $result);
        if (true === ($result->details['paused'] ?? false)) {
            $output->writeln('note: the task is paused; a manual trigger is allowed nevertheless');
        }

        return ScheduleCommandSupport::exitCode($result);
    }
}
