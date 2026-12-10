<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tracking;

use Symfony\Component\Uid\Uuid;

/**
 * Logical worker of this process [tech-decisions/TD-039]: UUIDv7 per process start of the receiving process and a
 * readable label
 * hostname:parentPid>executorPid (sequential hostname:pid). The worker registry builds on it.
 *
 * @internal
 */
final class WorkerIdentity
{
    private ?string $id = null;
    private ?int $pid = null;

    public function id(): string
    {
        $pid = getmypid() ?: 0;
        if (null === $this->id || $pid !== $this->pid) {
            $this->id = Uuid::v7()->toRfc4122();
            $this->pid = $pid;
        }

        return $this->id;
    }

    public function restart(): void
    {
        $this->id = null;
    }

    public static function label(int $receiverPid, ?int $executorPid): string
    {
        $label = (gethostname() ?: 'unknown').':'.$receiverPid;

        return null !== $executorPid && $executorPid !== $receiverPid ? $label.'>'.$executorPid : $label;
    }
}
