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
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Read\LiveData;
use Vivace\MessengerInsightBundle\Read\Period;
use Vivace\MessengerInsightBundle\Statistics\Kpis;
use Vivace\MessengerInsightBundle\Statistics\Measure;
use Vivace\MessengerInsightBundle\Statistics\Snapshot;
use Vivace\MessengerInsightBundle\Statistics\StatisticsSnapshots;
use Vivace\MessengerInsightBundle\Transport\CountState;
use Vivace\MessengerInsightBundle\Worker\WorkerView;

/**
 * Live view of the workers, the transports and the journal key figures in the terminal. It redraws every second from
 * the shared read services: journal figures come from the shared statistics snapshots (the same TTL and coordinated
 * recomputation as the backend; the native stampede protection does not work in the CLI), workers and transport counts
 * are re-read at their own intervals, so a redraw alone causes no database or broker query. Missing infrastructure and
 * unsupported counts are shown as such, never as 0. No payload, no message data beyond class names.
 *
 * Without an interactive terminal, or with --once, it prints one view and ends. q or Ctrl+C end the live view.
 *
 * @internal the command line is the contract, not the class
 */
#[AsCommand(name: 'messenger:insight', description: 'Live view of workers, transports and journal key figures')]
final class InsightCommand extends Command implements SignalableCommandInterface
{
    use InvalidInputExitCode;

    /** Re-read intervals in seconds; the journal figures follow the snapshot TTL. */
    private const int WORKER_INTERVAL = 5;
    private const int TRANSPORT_INTERVAL = 5;

    private bool $stop = false;

    public function __construct(
        private readonly LiveData $live,
        private readonly StatisticsSnapshots $statistics,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Print one view and end')
            ->addOption('transport', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this transport (repeatable); also filters the journal figures')
            ->addOption('period', null, InputOption::VALUE_REQUIRED, 'Period of the journal figures: '.implode(', ', Period::PRESETS), '24h');
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return \defined('SIGINT') ? [\SIGINT, \SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stop = true;

        return false; // end the loop cleanly, restore the terminal
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $period = $input->getOption('period');
        $transports = $input->getOption('transport');
        $transports = \is_array($transports) ? array_values(array_filter($transports, \is_string(...))) : [];
        $known = $this->live->transportNames();
        $unknown = null === $known ? $transports : array_values(array_diff($transports, $known));
        if ([] !== $unknown) {
            $output->writeln(\sprintf('<error>Unknown transport: %s.</error>', implode(', ', $unknown)));

            return Command::INVALID;
        }
        try {
            $filter = $this->filter(\is_string($period) ? $period : '', $transports);
        } catch (InvalidFilter) {
            $output->writeln('<error>Invalid option --period: use one of '.implode(', ', Period::PRESETS).'.</error>');

            return Command::INVALID;
        }
        $interactive = !$input->getOption('once') && $input->isInteractive() && $output->isDecorated() && \defined('STDIN') && stream_isatty(\STDIN);
        if (!$interactive) {
            $this->render($output, $filter, $transports, $this->collect($filter, $transports), false);

            return Command::SUCCESS;
        }

        return $this->loop($output, \is_string($period) ? $period : '24h', $transports);
    }

    /**
     * @param list<string> $transports
     */
    private function loop(OutputInterface $output, string $period, array $transports): int
    {
        // the terminal mode changes only when Ctrl+C can end the loop cleanly (signal handling); otherwise q needs Enter
        $stty = Terminal::hasSttyAvailable() && \function_exists('pcntl_signal') ? shell_exec('stty -g') : null;
        if (\is_string($stty)) {
            shell_exec('stty -icanon -echo');
        }
        $data = null;
        $next = ['kpis' => 0, 'workers' => 0, 'transports' => 0];
        try {
            while (!$this->stop) {
                $filter = $this->filter($period, $transports); // a rolling window, rounded by the snapshot TTL
                $data = $this->collect($filter, $transports, $data, $next);
                $output->write("\033[H\033[2J");
                $this->render($output, $filter, $transports, $data, true);
                $read = [\STDIN];
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, 1);
                if (\is_int($ready) && $ready > 0 && 'q' === strtolower((string) fgetc(\STDIN))) {
                    break;
                }
            }
        } finally {
            if (\is_string($stty)) {
                shell_exec('stty '.escapeshellarg(trim($stty)));
            }
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $transports
     *
     * @throws InvalidFilter
     */
    private function filter(string $period, array $transports): ExecutionFilter
    {
        $query = ['period' => $period];
        if ([] !== $transports) {
            $query['transport'] = $transports;
        }

        return ExecutionFilter::fromQuery($query, new \DateTimeImmutable(), $this->live->zone(), '24h');
    }

    /**
     * Every part is re-read only after its interval (journal figures: the snapshot TTL), so a redraw alone causes no
     * query, also when the snapshot cache is unavailable or a computation fails.
     *
     * @param list<string>                                                                                         $transports
     * @param ?array{kpis: Snapshot<Kpis>, workers: mixed, transports: mixed, workers_at: int, transports_at: int} $previous
     * @param array{kpis: int, workers: int, transports: int}                                                      $next
     *
     * @return array{kpis: Snapshot<Kpis>, workers: mixed, transports: mixed, workers_at: int, transports_at: int}
     */
    private function collect(ExecutionFilter $filter, array $transports, ?array $previous = null, array &$next = ['kpis' => 0, 'workers' => 0, 'transports' => 0]): array
    {
        $now = time();
        $data = $previous ?? ['kpis' => Snapshot::empty('unavailable'), 'workers' => null, 'transports' => null, 'workers_at' => 0, 'transports_at' => 0];
        if (null === $previous || $now >= $next['kpis']) {
            $data['kpis'] = $this->statistics->kpis($filter, StatisticsSnapshots::KPI_TTL);
            $next['kpis'] = $now + StatisticsSnapshots::KPI_TTL;
        }
        if (null === $previous || $now >= $next['workers']) {
            $data['workers'] = $this->safely(fn (): mixed => $this->live->workers());
            $data['workers_at'] = $now;
            $next['workers'] = $now + self::WORKER_INTERVAL;
        }
        if (null === $previous || $now >= $next['transports']) {
            $data['transports'] = $this->safely(fn (): mixed => $this->live->transports($transports));
            $data['transports_at'] = $now;
            $next['transports'] = $now + self::TRANSPORT_INTERVAL;
        }

        return $data;
    }

    /**
     * @param list<string>                                                                                        $transports
     * @param array{kpis: Snapshot<Kpis>, workers: mixed, transports: mixed, workers_at: int, transports_at: int} $data
     */
    private function render(OutputInterface $output, ExecutionFilter $filter, array $transports, array $data, bool $live): void
    {
        $zone = $this->live->zone();
        $output->writeln(\sprintf('<info>Messenger Insight</info>  %s  period %s%s%s', (new \DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s T'), $filter->period->name, [] === $transports ? '' : '  transports '.implode(', ', $transports), $live ? '  (q or Ctrl+C to quit)' : ''));
        $output->writeln('');
        $this->renderWorkers($output, $data['workers']);
        $output->writeln('');
        $this->renderTransports($output, $data['transports']);
        $output->writeln('');
        $this->renderJournal($output, $data['kpis'], $zone);
    }

    private function renderWorkers(OutputInterface $output, mixed $workers): void
    {
        if (false === $this->live->hasWorkers()) {
            $output->writeln('<comment>Workers</comment>  worker monitoring is disabled');

            return;
        }
        if (!$workers instanceof \Vivace\MessengerInsightBundle\Worker\WorkerList) {
            $output->writeln('<comment>Workers</comment>  <error>unavailable</error> (the worker registry cannot be read)');

            return;
        }
        $output->writeln(\sprintf('<comment>Workers</comment>  registry %s%s', $workers->state->value, $workers->truncated ? ', list truncated' : ''));
        if ([] === $workers->workers) {
            $output->writeln('  no worker observed');
        }
        foreach ($workers->workers as $worker) {
            \assert($worker instanceof WorkerView);
            $output->writeln(\sprintf('  %-28s %-9s %-12s last seen %s  %s', $worker->host.':'.$worker->pid, $worker->freshness->value, $worker->activity->value, null === $worker->ageSeconds ? '-' : $worker->ageSeconds.' s ago', implode(', ', $worker->transports)));
        }
    }

    private function renderTransports(OutputInterface $output, mixed $transports): void
    {
        if (!\is_array($transports) || !($transports['enabled'] ?? false)) {
            $output->writeln('<comment>Transports</comment>  '.(\is_array($transports) ? 'the transport integration is disabled' : '<error>unavailable</error>'));

            return;
        }
        $output->writeln('<comment>Transports</comment>  messages waiting (native count semantics per transport)');
        foreach (\is_array($transports['transports'] ?? null) ? $transports['transports'] : [] as $row) {
            if (!\is_array($row) || !\is_object($row['info'] ?? null) || !\is_object($row['count'] ?? null)) {
                continue;
            }
            $count = $row['count'];
            \assert($count instanceof \Vivace\MessengerInsightBundle\Transport\CountResult);
            $text = match ($count->state) {
                CountState::Ok => (string) $count->count.($count->stale ? ' (stale)' : ''),
                CountState::Unsupported => 'not supported',
                CountState::NotApplicable => 'not applicable',
                CountState::Unavailable => 'unavailable',
                default => 'unknown',
            };
            $info = $row['info'];
            \assert($info instanceof \Vivace\MessengerInsightBundle\Transport\TransportInfo);
            $output->writeln(\sprintf('  %-24s %-16s %s', $info->name, $text, $info->category));
        }
    }

    /**
     * @param Snapshot<Kpis> $snapshot
     */
    private function renderJournal(OutputInterface $output, Snapshot $snapshot, \DateTimeZone $zone): void
    {
        $state = match ($snapshot->state) {
            Snapshot::FRESH => 'fresh',
            Snapshot::STALE => 'stale',
            default => 'unavailable',
        };
        $time = null === $snapshot->computedAt ? '' : ', computed '.$snapshot->computedAt->setTimezone($zone)->format('H:i:s');
        $output->writeln(\sprintf('<comment>Journal</comment>  %s%s', $state, $time));
        $kpis = $snapshot->value;
        if (!$kpis instanceof Kpis) {
            $output->writeln('  the journal figures are unavailable'.(null === $snapshot->reason ? '' : ' ('.$snapshot->reason.')'));

            return;
        }
        $rate = static fn (?float $r): string => null === $r ? '-' : number_format($r * 100, 1).' %';
        $avg = static fn (Measure $m, string $unit): string => null === $m->average ? '-' : number_format($m->average, 0, '.', "'").' '.$unit.' (n='.$m->samples.')';
        $output->writeln(\sprintf('  attempts %d - handled %d - retrying %d - failed %d - skipped %d', $kpis->attempts(), $kpis->handled, $kpis->retrying, $kpis->failed, $kpis->skipped));
        $output->writeln(\sprintf('  completion failure rate %s - attempt failure rate %s - retry rate %s', $rate($kpis->completionFailureRate()), $rate($kpis->attemptFailureRate()), $rate($kpis->retryRate())));
        $output->writeln(\sprintf('  wait %s - queue latency %s - run %s', $avg($kpis->wait, 'ms'), $avg($kpis->queueLatency, 'ms'), $avg($kpis->run, 'ms')));
        $output->writeln(\sprintf('  throughput %s per minute', null === $kpis->throughputPerMinute ? '-' : number_format($kpis->throughputPerMinute, 2)));
    }

    private function safely(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable) {
            return false; // shown as unavailable, never as an empty or zero value
        }
    }
}
