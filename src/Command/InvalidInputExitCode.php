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
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The command line contract of the Insight commands: a console parse error (unknown option, missing value or argument)
 * is invalid input with exit code 2, like every other invalid input, instead of the native 1.
 *
 * @internal
 */
trait InvalidInputExitCode
{
    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (InvalidOptionException|InvalidArgumentException|RuntimeException $e) {
            if (!$this->bindsInput($e)) {
                throw $e;
            }
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('<error>'.$e->getMessage().'</error>');

            return Command::INVALID;
        }
    }

    /**
     * Only the exceptions of the input binding and validation: everything else keeps the native handling.
     */
    private function bindsInput(\Throwable $e): bool
    {
        foreach ($e->getTrace() as $frame) {
            if (\in_array($frame['function'], ['bind', 'validate', 'parse'], true) && str_contains((string) ($frame['class'] ?? ''), 'Input')) {
                return true;
            }
        }

        return false;
    }
}
