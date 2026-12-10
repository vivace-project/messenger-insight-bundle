<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

/**
 * Executions related by trace, message id, correlation or scheduler run, at most 200 [tech-decisions/TD-091]; a reached
 * limit is reported (further rows may exist), never silently cut.
 */
final readonly class RelatedExecutions
{
    public const string TRACE = 'trace';
    public const string MESSAGE = 'message';
    public const string CORRELATION = 'correlation';
    public const string RUN = 'run';

    /**
     * @param list<ExecutionListItem> $items oldest first
     */
    public function __construct(
        public string $kind,
        public array $items,
        public int $limit,
        public bool $limitReached,
    ) {
    }
}
