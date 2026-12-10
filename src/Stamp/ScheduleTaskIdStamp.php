<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Stamp;

use Vivace\MessengerInsightBundle\Scheduling\TaskIds;

/**
 * Explicit, definition-stable task id of a recurring message, attached by the application through the native envelope
 * or attribute stamps of the task.
 *
 * It takes precedence over the native RecurringMessage id, which changes with the message parameters and the trigger
 * expression. The effective identity is schedule name + task id [tech-decisions/TD-063]. Validated: 1 to 255
 * characters, letters, digits and "._:-", starting with a letter or digit; compared exactly. An invalid id is ignored
 * (the native id applies) and reported by the inspector.
 */
final readonly class ScheduleTaskIdStamp implements InsightStampInterface
{
    public function __construct(public string $id)
    {
    }

    public function isValid(): bool
    {
        return TaskIds::isValidExplicit($this->id);
    }

    /**
     * @return array{v: int, id: string}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'id' => $this->id];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->id = StampValues::string($data['id'] ?? null) ?? '';
    }
}
