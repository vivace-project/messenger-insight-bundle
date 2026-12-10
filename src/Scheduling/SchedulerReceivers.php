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
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;

/**
 * Positive identification of the native scheduler receivers: the receiver names come from the actually registered
 * transport definitions with a schedule:// DSN (SchedulerIntegrationPass), and the receiver object must be a native
 * SchedulerTransport. No identification by the receiver name prefix alone [tech-decisions/TD-066].
 *
 * @internal
 */
final class SchedulerReceivers
{
    /** @var array<string, bool> */
    private array $verified = [];

    /**
     * @param array<string, string> $receivers receiver name => schedule name
     */
    public function __construct(
        private readonly array $receivers,
        private readonly ?ContainerInterface $receiverLocator,
    ) {
    }

    /**
     * Whether the receiver is the native scheduler transport of exactly this schedule.
     */
    public function isOriginalStep(string $receiverName, string $scheduleName): bool
    {
        if (($this->receivers[$receiverName] ?? null) !== $scheduleName) {
            return false;
        }

        return $this->verified[$receiverName] ??= $this->isSchedulerTransport($receiverName);
    }

    /**
     * @return array<string, string> receiver name => schedule name
     */
    public function all(): array
    {
        return $this->receivers;
    }

    private function isSchedulerTransport(string $receiverName): bool
    {
        try {
            return null !== $this->receiverLocator && $this->receiverLocator->has($receiverName)
                && $this->receiverLocator->get($receiverName) instanceof SchedulerTransport;
        } catch (\Throwable) {
            return false;
        }
    }
}
