<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

/**
 * Bounded listing of one transport: always loaded with an explicit limit (default 50, maximum 500), no
 * artificial pagination and no full queue scan. "n of reported m" needs the separate count; $limitReached means more
 * messages may exist.
 */
final readonly class MessageListing
{
    public const string OK = 'ok';
    public const string UNSUPPORTED = 'unsupported';
    public const string UNAVAILABLE = 'unavailable';

    /**
     * @param list<MessageSummary> $messages
     */
    public function __construct(
        public string $transport,
        public string $state,
        public array $messages,
        public int $limit,
        public bool $limitReached,
        public ?string $reason = null,
    ) {
    }
}
