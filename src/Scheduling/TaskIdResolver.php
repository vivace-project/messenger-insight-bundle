<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Scheduling;

use Psr\Container\ContainerInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Vivace\MessengerInsightBundle\Stamp\ScheduleRunStamp;

/**
 * Effective task id of an observed native triggering, under the same rule as the inspection, so that a task pause,
 * the run history and a manual trigger refer to the same identity [tech-decisions/TD-063].
 *
 * Resolved once per native MessageContext (all messages of a triggering): one getSchedule() call of the provider,
 * as the native scheduler listener makes for every message; no message factory or dynamic provider is called. A
 * definition that cannot be resolved falls back to the native id.
 *
 * @internal
 */
final class TaskIdResolver
{
    /** @var \WeakMap<MessageContext, array{0: string, 1: string}> */
    private \WeakMap $resolved;

    public function __construct(
        private readonly ContainerInterface $providers,
    ) {
        $this->resolved = new \WeakMap();
    }

    /**
     * @return array{0: string, 1: string} task id and its source
     */
    public function forContext(MessageContext $context): array
    {
        return $this->resolved[$context] ??= $this->resolve($context);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolve(MessageContext $context): array
    {
        try {
            $provider = $this->providers->get($context->name);
            if ($provider instanceof ScheduleProviderInterface) {
                foreach ($provider->getSchedule()->getRecurringMessages() as $recurring) {
                    if ($recurring->getId() === $context->id) {
                        $task = TaskIds::ofTask($recurring, $context);

                        return [$task['id'], $task['source']];
                    }
                }
            }
        } catch (\Throwable) {
            // the native id below
        }

        return [$context->id, ScheduleRunStamp::SOURCE_NATIVE];
    }
}
