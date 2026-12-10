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
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\AuditFaultConnection;

/**
 * The four scheduler commands: options, output with mutation result and audit status, exit codes 0 (success),
 * 1 (execution failure or partial result) and 2 (invalid input); the same services and rules as the backend.
 *
 * Proves [test-plan/TM-60, TM-85, TM-109]
 */
#[Group('scheduler')]
final class ScheduleCommandsTest extends InsightTestCase
{
    public function testListPauseResumeAndTrigger(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        $list = $this->command('messenger:insight:schedule:list', ['--format' => 'json']);
        self::assertSame(0, $list->getStatusCode());
        $data = json_decode($list->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $names = array_column(\is_array($data['schedules'] ?? null) ? $data['schedules'] : [], 'name');
        self::assertSame(['mi_attr', 'mi_dup', 'mi_main', 'mi_mh', 'mi_run', 'mi_trigger'], $names);
        self::assertStringContainsString('not the native catch-up queue', $this->command('messenger:insight:schedule:list')->getDisplay());
        self::assertSame(2, $this->command('messenger:insight:schedule:list', ['--format' => 'xml'])->getStatusCode());

        $pause = $this->command('messenger:insight:schedule:pause', ['schedule' => 'mi_run', 'task' => 'direct', '--duration' => '2h', '--reason' => 'maintenance', '--actor' => 'ops']);
        self::assertSame(0, $pause->getStatusCode(), $pause->getDisplay());
        self::assertStringContainsString('pause: success (paused)', $pause->getDisplay());
        self::assertStringContainsString('audit: success', $pause->getDisplay());
        self::assertStringContainsString('"active": true', $this->command('messenger:insight:schedule:list', ['--paused' => true, '--format' => 'json'])->getDisplay());
        self::assertSame(2, $this->command('messenger:insight:schedule:pause', ['schedule' => 'nope'])->getStatusCode(), 'unknown schedule: invalid input');
        self::assertSame(2, $this->command('messenger:insight:schedule:pause', ['schedule' => 'mi_run', '--until' => 'not a time'])->getStatusCode());
        self::assertSame(2, $this->command('messenger:insight:schedule:pause', ['schedule' => 'mi_run', '--until' => '1h', '--duration' => '1h'])->getStatusCode());
        self::assertSame(1, $this->command('messenger:insight:schedule:pause', ['schedule' => 'mi_dup', '--task' => 'same'])->getStatusCode(), 'ambiguous task: refused execution');

        self::assertSame(0, $this->command('messenger:insight:schedule:resume', ['schedule' => 'mi_run', 'task' => 'direct'])->getStatusCode());
        self::assertSame(1, $this->command('messenger:insight:schedule:resume', ['schedule' => 'mi_run', 'task' => 'direct'])->getStatusCode(), 'not paused');
        self::assertSame(2, $this->command('messenger:insight:schedule:resume', [])->getStatusCode(), 'neither a schedule nor --all');
        $this->command('messenger:insight:schedule:pause', ['schedule' => 'mi_run']);
        self::assertStringContainsString('resume --all: success', $this->command('messenger:insight:schedule:resume', ['--all' => true])->getDisplay());

        $trigger = $this->command('messenger:insight:schedule:trigger', ['schedule' => 'mi_trigger', '--task' => 'one']);
        self::assertSame(0, $trigger->getStatusCode(), $trigger->getDisplay());
        self::assertMatchesRegularExpression('/run_id: [0-9a-f-]{36}/', $trigger->getDisplay());
        self::assertSame(1, $this->command('messenger:insight:schedule:trigger', ['schedule' => 'mi_trigger', '--task' => 'sync'])->getStatusCode(), 'refused route');
        self::assertSame(2, $this->command('messenger:insight:schedule:trigger', ['schedule' => 'mi_trigger'])->getStatusCode(), '--task required');
        self::assertSame(2, $this->command('messenger:insight:schedule:trigger', ['schedule' => 'mi_trigger', '--task' => 'nope'])->getStatusCode(), 'unknown task: invalid input');
        $audits = $this->journalConnection()->fetchAllAssociative("SELECT source, actor_identifier FROM messenger_audit WHERE action = 'schedule_pause' ORDER BY id");
        self::assertSame(['cli', 'ops'], [$audits[0]['source'], $audits[0]['actor_identifier']]);
    }

    public function testTheListReportsAnUnknownPauseStateDuringAStoreOutage(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]] + self::faultJournal());
        AuditFaultConnection::$failPause = true;
        try {
            $text = $this->command('messenger:insight:schedule:list');
            $json = $this->command('messenger:insight:schedule:list', ['--format' => 'json']);
        } finally {
            AuditFaultConnection::reset();
        }
        self::assertSame(1, $text->getStatusCode(), 'a partial result');
        self::assertStringContainsString('Pause state unknown', $text->getDisplay());
        self::assertSame(1, $json->getStatusCode());
        self::assertStringContainsString('"pause_state": "unknown"', $json->getDisplay());
    }

    public function testAChangeAsksInAnInteractiveTerminalAndNoInteractionRunsIt(): void
    {
        $this->bootApp(['insight' => ['workers' => ['enabled' => false]]]);
        foreach ([['messenger:insight:schedule:pause', ['schedule' => 'mi_main']], ['messenger:insight:schedule:resume', ['--all' => true]], ['messenger:insight:schedule:trigger', ['schedule' => 'mi_trigger', '--task' => 'one']]] as [$name, $input]) {
            $declined = $this->command($name, $input, ['no']);
            self::assertSame(1, $declined->getStatusCode(), $name);
            self::assertStringContainsString('aborted, nothing was changed', $declined->getDisplay(), $name);
        }
        $entries = $this->journalConnection()->fetchOne('SELECT COUNT(*) FROM messenger_audit');
        self::assertTrue(is_numeric($entries) && 0 === (int) $entries, 'nothing was done, no audit entry');
        $confirmed = $this->command('messenger:insight:schedule:pause', ['schedule' => 'mi_main'], ['yes']);
        self::assertSame(0, $confirmed->getStatusCode(), $confirmed->getDisplay());
        self::assertSame(0, $this->command('messenger:insight:schedule:resume', ['schedule' => 'mi_main'])->getStatusCode(), '--no-interaction');
    }

    /**
     * @param array<string, mixed> $input
     * @param ?list<string>        $answers null: --no-interaction; otherwise the answers of an interactive terminal
     */
    private function command(string $name, array $input = [], ?array $answers = null): CommandTester
    {
        \assert(null !== $this->kernel);
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find($name));
        $tester->setInputs($answers ?? []);
        $tester->execute($input, ['interactive' => null !== $answers]);

        return $tester;
    }
}
