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
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Vivace\MessengerInsightBundle\Diagnostics\CheckStatus;
use Vivace\MessengerInsightBundle\Diagnostics\Doctor;
use Vivace\MessengerInsightBundle\Diagnostics\DoctorCheck;

/**
 * Installation and configuration diagnosis without business side effects. Exit codes: 1 with a FAIL (with --strict
 * also with a WARN), 2 for invalid input, otherwise 0; a missing optional integration is SKIP.
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight:doctor', description: 'Check the installation and configuration of Messenger Insight (no side effects)')]
final class DoctorCommand extends Command
{
    use InvalidInputExitCode;

    private const array LABELS = ['pass' => 'PASS', 'warn' => 'WARN', 'fail' => 'FAIL', 'skip' => 'SKIP'];
    private const array STYLES = ['pass' => 'info', 'warn' => 'comment', 'fail' => 'error', 'skip' => 'fg=gray'];

    public function __construct(private readonly Doctor $doctor)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Treat warnings as failures (exit code 1)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if ('text' !== $format && 'json' !== $format) {
            $output->writeln('<error>Invalid option --format: use text or json.</error>');

            return Command::INVALID;
        }
        $strict = true === $input->getOption('strict');
        $report = $this->doctor->run();
        if ('json' === $format) {
            $output->writeln(json_encode([
                'status' => 0 === $report->exitCode($strict) ? 'ok' : 'failed',
                'strict' => $strict,
                'counts' => $report->counts(),
                'checks' => array_map(static fn (DoctorCheck $c): array => ['area' => $c->area, 'id' => $c->id, 'status' => $c->status->value, 'message' => $c->message, 'details' => (object) $c->details], $report->checks),
                'notes' => $report->notes,
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR));

            return $report->exitCode($strict);
        }
        $area = null;
        foreach ($report->checks as $check) {
            if ($check->area !== $area) {
                $area = $check->area;
                $output->writeln(['', '<comment>'.ucfirst($area).'</comment>']);
            }
            $status = $check->status->value;
            $output->writeln(\sprintf('  <%s>%s</> %s - %s', self::STYLES[$status], self::LABELS[$status], $check->id, $check->message));
            foreach ($check->details as $key => $value) {
                $text = ScheduleCommandSupport::text($value) ?? json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
                if (null !== $value && '' !== $text && false !== $text) {
                    $output->writeln(\sprintf('         %s: %s', $key, $text), OutputInterface::VERBOSITY_VERBOSE);
                }
            }
        }
        $output->writeln(['', '<comment>Notes</comment>']);
        foreach ($report->notes as $note) {
            $output->writeln('  - '.$note);
        }
        $counts = $report->counts();
        $output->writeln(['', \sprintf('%d pass, %d warn, %d fail, %d skip%s', $counts[CheckStatus::Pass->value], $counts[CheckStatus::Warn->value], $counts[CheckStatus::Fail->value], $counts[CheckStatus::Skip->value], $strict ? ' (strict: warnings fail)' : '')]);

        return $report->exitCode($strict);
    }
}
