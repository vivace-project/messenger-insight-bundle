<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Doctrine;

/**
 * Physical expectations of the three Insight tables on MySQL/MariaDB that the Doctrine comparator does not see
 * (collation, precision). Used by the schema listener (generation) and the physical
 * schema inspector (verification, negative test).
 *
 * Collation: utf8mb4_bin for technical identities, case-sensitive tags and JSON-like text that must
 * compare exactly; utf8mb4_unicode_ci for human-readable text (label, error message, reason); technical actor
 * identities are binary [tech-decisions/TD-115].
 *
 * @internal
 */
final class SchemaSpecification
{
    public const string BIN = 'utf8mb4_bin';
    public const string TEXT = 'utf8mb4_unicode_ci';

    /** @var array<string, array<string, string>> table => column => collation */
    public const array COLLATIONS = [
        'messenger_execution' => [
            'message_id' => self::BIN,
            'correlation_id' => self::BIN,
            'causation_id' => self::BIN,
            'message_class' => self::BIN,
            'label' => self::TEXT,
            'tag_path' => self::BIN,
            'bus' => self::BIN,
            'transport' => self::BIN,
            'execution_mode' => self::BIN,
            'outcome' => self::BIN,
            'skip_reason' => self::BIN,
            'worker' => self::BIN,
            'error_class' => self::BIN,
            'error_message' => self::TEXT,
            'application_version' => self::BIN,
            'schedule_name' => self::BIN,
            'schedule_task_id' => self::BIN,
        ],
        'messenger_schedule_pause' => [
            'schedule_name' => self::BIN,
            'task_id' => self::BIN,
            'scope_key' => self::BIN,
            'paused_by' => self::BIN, // technical actor identity
            'reason' => self::TEXT,
        ],
        'messenger_audit' => [
            'action' => self::BIN,
            'actor_identifier' => self::BIN, // technical actor identity
            'source' => self::BIN,
            'target_type' => self::BIN,
            'target_identifier' => self::BIN,
            'status' => self::BIN,
        ],
    ];

    /** @var array<string, list<string>> table => millisecond columns (DATETIME(3)) */
    public const array MILLISECONDS = [
        'messenger_execution' => ['dispatched_at', 'queued_at', 'available_at', 'received_at', 'started_at', 'finished_at', 'schedule_triggered_at'],
        'messenger_schedule_pause' => ['paused_at', 'last_skipped_at'],
        'messenger_audit' => ['created_at', 'finished_at'],
    ];

    /** @var array<string, list<string>> table => second-precise columns (DATETIME(0)) */
    public const array SECONDS = [
        'messenger_schedule_pause' => ['resume_at'],
    ];

    /** @var array<string, list<string>> table => BIGINT columns besides the primary key */
    public const array BIGINTS = [
        'messenger_execution' => ['wait_ms', 'queue_latency_ms', 'run_ms', 'memory_peak'],
        'messenger_schedule_pause' => ['skipped_count'],
    ];
}
