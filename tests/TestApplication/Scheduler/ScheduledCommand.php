<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Scheduler;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * An attribute-based command task (native RunCommandMessage) of the schedule "mi_attr"; logs every run.
 */
#[AsCommand('mi-test:scheduled-command')]
#[AsCronTask('0 6 * * *', schedule: 'mi_attr', arguments: '--note=cron')]
final class ScheduledCommand extends Command
{
    public function __construct(#[Autowire(param: 'mi_test.state_dir')] private readonly string $stateDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('note', null, InputOption::VALUE_REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $note = $input->getOption('note');
        file_put_contents($this->stateDir.'/scheduled-command.log', 'command '.(\is_string($note) ? $note : '')."\n", \FILE_APPEND | \LOCK_EX);

        return Command::SUCCESS;
    }
}
