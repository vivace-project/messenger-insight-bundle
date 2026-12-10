<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Vivace\MessengerInsightBundle\Statistics\SnapshotCache;

/**
 * One snapshot request of a process (coordination evidence): the computation appends to computations.log in
 * the state directory and takes the given time; the result is printed as JSON.
 */
#[AsCommand('mi-test:snapshot-probe')]
final class SnapshotProbeCommand extends Command
{
    public function __construct(
        private readonly ?SnapshotCache $cache,
        private readonly string $stateDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED)->addArgument('ttl', InputArgument::REQUIRED)->addArgument('sleep_ms', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('name');
        $ttl = $input->getArgument('ttl');
        $sleep = $input->getArgument('sleep_ms');
        \assert(\is_string($name) && is_numeric($ttl) && is_numeric($sleep));
        $sleep = (int) $sleep;
        $file = $this->stateDir.'/computations.log';
        if (null === $this->cache) {
            $output->writeln('{"state":"no_cache"}'); // kill switch: no snapshot cache

            return Command::FAILURE;
        }
        $snapshot = $this->cache->get('probe', [$name], (int) $ttl, static function () use ($file, $sleep): array {
            file_put_contents($file, (getmypid() ?: 0)."\n", \FILE_APPEND | \LOCK_EX);
            usleep($sleep * 1000);

            return ['pid' => getmypid() ?: 0];
        });
        $output->writeln(json_encode(['state' => $snapshot->state, 'computed_now' => $snapshot->computedNow, 'reason' => $snapshot->reason, 'computed_at' => $snapshot->computedAt?->format('U.u'), 'value' => $snapshot->value], \JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
