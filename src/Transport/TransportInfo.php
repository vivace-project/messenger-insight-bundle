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
 * Metadata of one configured transport from the native registry: no DSN, no connection
 * details. Capabilities are derived from the interfaces and the verified semantics of the actual receiver object; the
 * retry and remove capabilities here are the transport-intrinsic part, the action conditions (lock store, sender guard,
 * transaction state) are added by MessageActions.
 */
final readonly class TransportInfo
{
    public const string CATEGORY_ASYNC = 'async';
    public const string CATEGORY_SYNC = 'sync';
    public const string CATEGORY_FAILURE = 'failure';
    public const string CATEGORY_SCHEDULER = 'scheduler';
    public const string FAILURE_KNOWN = 'known';
    public const string FAILURE_NONE = 'none';
    public const string FAILURE_UNKNOWN = 'unknown';

    /**
     * @param ?string      $class            short class of the actual transport object (null when it could not be created)
     * @param ?string      $failureTransport failure transport of this transport (when $failureMapping is "known")
     * @param list<string> $outboxFor        target transports whose outbox this transport is
     * @param ?string      $outbox           outbox transport of this target
     * @param list<string> $aliases          other transports known to address the same physical target (declared or
     *                                       reliably detected)
     * @param ?string      $idFormat         native id format accepted for actions ("doctrine", "redis"), null otherwise
     */
    public function __construct(
        public string $name,
        public bool $available,
        public ?string $error,
        public ?string $class,
        public string $category,
        public bool $isFailureTransport,
        public string $failureMapping,
        public ?string $failureTransport,
        public array $outboxFor,
        public ?string $outbox,
        public ?string $countSemantics,
        public Capability $count,
        public Capability $list,
        public Capability $find,
        public Capability $payload,
        public Capability $retry,
        public Capability $remove,
        public array $aliases,
        public ?string $idFormat,
    ) {
    }
}
