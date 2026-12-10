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
 * Scheduler run of a message: one UUIDv7 per observed native triggering, or per manual trigger.
 *
 * Added only by the Insight scheduler integration: in the positively identified original scheduler step, or by the
 * manual task trigger. It travels with native redispatch and retries, so they keep the run [tech-decisions/TD-064].
 * It carries no executable trigger. Transportable technical stamp: explicit serialized form, unknown fields ignored,
 * removed under the none policy; over interop at most the run id as optional external correlation (never imported).
 */
final readonly class ScheduleRunStamp implements InsightStampInterface
{
    public const string SOURCE_NATIVE = 'native';
    public const string SOURCE_EXPLICIT = 'explicit';

    public function __construct(
        public string $runId,
        public string $scheduleName,
        public string $taskId,
        public int $triggeredAtMs,
        public bool $manual = false,
        public string $taskIdSource = self::SOURCE_NATIVE,
    ) {
    }

    public function isValid(): bool
    {
        return null !== StampValues::uuid($this->runId)
            && TaskIds::isValidScheduleName($this->scheduleName)
            && (self::SOURCE_EXPLICIT === $this->taskIdSource ? TaskIds::isValidExplicit($this->taskId) : TaskIds::isValidNative($this->taskId))
            && null !== StampValues::unixMs($this->triggeredAtMs);
    }

    /**
     * Technical tags of this run: schedule, schedule:<schedule>, schedule:<schedule>:<task>, manual.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        $schedule = 'schedule:'.$this->scheduleName;
        $tags = ['schedule', $schedule, $schedule.':'.$this->taskId];

        return $this->manual ? [...$tags, 'manual'] : $tags;
    }

    /**
     * @return array{v: int, run_id: string, schedule: string, task: string, triggered_at: int, manual: bool, task_id_source: string}
     */
    public function __serialize(): array
    {
        return ['v' => 1, 'run_id' => $this->runId, 'schedule' => $this->scheduleName, 'task' => $this->taskId, 'triggered_at' => $this->triggeredAtMs, 'manual' => $this->manual, 'task_id_source' => $this->taskIdSource];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->runId = StampValues::uuid($data['run_id'] ?? null) ?? '';
        $this->scheduleName = StampValues::string($data['schedule'] ?? null) ?? '';
        $this->taskId = StampValues::string($data['task'] ?? null) ?? '';
        $this->triggeredAtMs = StampValues::unixMs($data['triggered_at'] ?? null) ?? 0;
        $this->manual = StampValues::bool($data['manual'] ?? null, false);
        $this->taskIdSource = self::SOURCE_EXPLICIT === ($data['task_id_source'] ?? null) ? self::SOURCE_EXPLICIT : self::SOURCE_NATIVE;
    }
}
