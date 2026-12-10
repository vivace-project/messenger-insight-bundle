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
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;

/**
 * Records every handling of an ActionMessage in the state directory (also from worker processes), so that a
 * test can prove that no handler ran in the administrative process.
 */
#[AsMessageHandler]
final readonly class ActionHandler
{
    public function __construct(
        #[Autowire(param: 'mi_test.state_dir')] private string $stateDir,
    ) {
    }

    public function __invoke(ActionMessage $message): void
    {
        file_put_contents($this->stateDir.'/action-handled.log', $message->id.' '.(getmypid() ?: 0)."\n", \FILE_APPEND | \LOCK_EX);
        if ($message->fail) {
            throw new \DomainException('action message '.$message->id.' fails');
        }
    }

    /**
     * @return list<string> handled message ids
     */
    public static function handled(string $stateDir): array
    {
        $file = $stateDir.'/action-handled.log';
        if (!is_file($file)) {
            return [];
        }

        return array_values(array_map(static fn (string $line): string => explode(' ', $line)[0], array_filter(explode("\n", (string) file_get_contents($file)))));
    }
}
