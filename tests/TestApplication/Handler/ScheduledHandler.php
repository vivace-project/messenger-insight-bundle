<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Handler;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\AsyncMessage;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ScheduledMessage;

/**
 * Records every handling of a ScheduledMessage in the state directory (also from worker processes); the
 * message "child" dispatches a new business message (its own trace, no inherited scheduler run); a failing message
 * fails until the file "scheduled-fail-off" exists in the state directory.
 */
#[AsMessageHandler]
final readonly class ScheduledHandler
{
    public function __construct(
        #[Autowire(param: 'mi_test.state_dir')] private string $stateDir,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ScheduledMessage $message): void
    {
        file_put_contents($this->stateDir.'/scheduled-handled.log', $message->id.' '.(getmypid() ?: 0)."\n", \FILE_APPEND | \LOCK_EX);
        if ('child' === $message->id) {
            $this->bus->dispatch(new AsyncMessage('child-of-scheduled'));
        }
        if ($message->fail && !is_file($this->stateDir.'/scheduled-fail-off')) {
            throw new \DomainException('scheduled message '.$message->id.' fails');
        }
    }

    /**
     * @return list<string> handled message ids
     */
    public static function handled(string $stateDir): array
    {
        $file = $stateDir.'/scheduled-handled.log';
        if (!is_file($file)) {
            return [];
        }

        return array_values(array_map(static fn (string $line): string => explode(' ', $line)[0], array_filter(explode("\n", (string) file_get_contents($file)))));
    }
}
