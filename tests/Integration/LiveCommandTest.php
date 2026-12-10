<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Vivace\MessengerInsightBundle\Journal\Outcome;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\Support\JournalRows;

/**
 * messenger:insight and the command set: one view without an interactive terminal (workers, transports, journal key
 * figures), counts that cannot be determined are never 0, the transport and period options, the journal figures from
 * the shared statistics snapshot (a second view within the TTL reads no journal), and exactly seven commands with the
 * scheduler integration, three without it, the doctor alone with the kill switch.
 *
 * Proves [test-plan/TM-83, TM-85]
 */
#[Group('scheduler')]
final class LiveCommandTest extends InsightTestCase
{
    use JournalRows;

    public function testOneViewWithoutTerminalFromTheSharedSnapshots(): void
    {
        $this->bootApp([]);
        $at = new \DateTimeImmutable('-10 minutes');
        foreach ([Outcome::Handled, Outcome::Handled, Outcome::Failed, Outcome::Retrying] as $outcome) {
            $this->record($at, $outcome, runMs: 10, errorClass: Outcome::Failed === $outcome ? 'RuntimeException' : null, payload: ['secret' => 'payload-value']);
        }

        $first = $this->command([]);

        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        $display = $first->getDisplay();
        self::assertStringContainsString('period 24h', $display);
        self::assertStringContainsString('attempts 4 - handled 2 - retrying 1 - failed 1 - skipped 0', $display);
        self::assertStringContainsString('completion failure rate 33.3 %', $display);
        self::assertMatchesRegularExpression('/Workers\s+registry index_missing\n\s+no worker observed/', $display, 'the registry state, not an empty list');
        self::assertMatchesRegularExpression('/sync\s+not applicable/', $display, 'no queue to count: not 0');
        self::assertStringNotContainsString('payload-value', $display);
        self::assertStringNotContainsString('q or Ctrl+C', $display, 'no live loop without a terminal');

        // the journal is gone: the second view within the snapshot TTL still shows the shared snapshot (no query)
        $this->journalConnection()->executeStatement('DROP TABLE messenger_execution');
        $second = $this->command([]);
        self::assertStringContainsString('attempts 4 - handled 2', $second->getDisplay(), 'read from the shared snapshot');

        $filtered = $this->command(['--transport' => ['sync'], '--period' => '1h', '--once' => true]);
        self::assertSame(0, $filtered->getStatusCode());
        self::assertStringContainsString('period 1h  transports sync', $filtered->getDisplay());
        self::assertDoesNotMatchRegularExpression('/^\s+async\s/m', $filtered->getDisplay(), 'only the selected transport');
        self::assertStringContainsString('the journal figures are unavailable', $filtered->getDisplay(), 'a new filter needs the journal: unavailable, never 0');
    }

    public function testInvalidOptionsAreRejected(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        self::assertSame(2, $this->command(['--transport' => ['nope']])->getStatusCode());
        self::assertSame(2, $this->command(['--period' => 'forever'])->getStatusCode());
        self::assertStringContainsString('worker monitoring is disabled', $this->command([])->getDisplay());
    }

    public function testExactlySevenCommandsAndOnlyTheAvailableOnes(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        self::assertSame(['messenger:insight', 'messenger:insight:doctor', 'messenger:insight:prune', 'messenger:insight:schedule:list', 'messenger:insight:schedule:pause', 'messenger:insight:schedule:resume', 'messenger:insight:schedule:trigger'], $this->commands());
        $this->bootApp(['insight' => ['workers' => ['enabled' => false], 'scheduler' => ['enabled' => false]]]);
        self::assertSame(['messenger:insight', 'messenger:insight:doctor', 'messenger:insight:prune'], $this->commands(), 'no scheduler command without the integration');
        $this->bootApp(['insight' => ['enabled' => false], 'no_schema' => true]);
        self::assertSame(['messenger:insight:doctor'], $this->commands(), 'the kill switch keeps only the doctor');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(array $input): CommandTester
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('messenger:insight'));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    /**
     * @return list<string>
     */
    private function commands(): array
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $names = array_values(array_filter(array_keys($application->all()), static fn (string $name): bool => str_starts_with($name, 'messenger:insight')));
        sort($names);

        return $names;
    }
}
