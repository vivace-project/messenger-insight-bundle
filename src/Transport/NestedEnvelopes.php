<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ChainStamp;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;

/**
 * Envelopes nested in the native ChainStamp and DispatchOnFailureStamp: they travel with the
 * outer envelope and are dispatched later with all their sendable stamps, so a transport policy and the transport
 * redaction must reach Insight stamps inside them at every depth. The native stamps themselves stay:
 * only the nested envelopes are mapped and a stamp is rebuilt when something changed; messages that are no Envelope
 * (business payloads, e.g. a RedispatchMessage) are never changed, no follow-up message is removed.
 *
 * No depth limit: the nesting depth is bounded by the native decoders (e.g. unserialize_max_depth) and by
 * what the application builds. A cycle - only possible through manipulated deserialization with references - is never
 * followed endlessly: it raises NestedEnvelopeCycleException (decoding: a native decoding failure). An envelope shared
 * at several places is mapped once (no exponential work).
 *
 * @internal
 */
final class NestedEnvelopes
{
    /**
     * @param \Closure(Envelope): Envelope $map applied to every nested envelope (after its own nested envelopes)
     *
     * @throws NestedEnvelopeCycleException
     */
    public static function map(Envelope $envelope, \Closure $map): Envelope
    {
        $memo = [];
        $path = [];

        return self::node($envelope, $map, $memo, $path);
    }

    /**
     * @param \Closure(Envelope): Envelope $map
     * @param array<int, Envelope>         $memo object id => envelope with mapped nested envelopes
     * @param array<int, true>             $path object ids of the envelopes being mapped (cycle detection)
     */
    private static function node(Envelope $envelope, \Closure $map, array &$memo, array &$path): Envelope
    {
        $id = spl_object_id($envelope);
        if (isset($path[$id])) {
            throw new NestedEnvelopeCycleException('A nested envelope contains itself.');
        }
        if (isset($memo[$id])) {
            return $memo[$id];
        }
        $chains = $envelope->all(ChainStamp::class);
        $failures = $envelope->all(DispatchOnFailureStamp::class);
        if ([] === $chains && [] === $failures) {
            return $memo[$id] = $envelope;
        }
        $path[$id] = true;
        $inner = static function (object $message) use ($map, &$memo, &$path): object {
            return $message instanceof Envelope ? $map(self::node($message, $map, $memo, $path)) : $message;
        };
        $changed = false;
        $newChains = [];
        foreach ($chains as $stamp) {
            $messages = $stamp->getMessages();
            $mapped = array_map($inner, $messages);
            $changed = $changed || $mapped !== $messages;
            $newChains[] = $mapped === $messages || [] === $mapped ? $stamp : new ChainStamp(...$mapped);
        }
        $newFailures = [];
        foreach ($failures as $stamp) {
            $message = $stamp->getMessage();
            $mapped = $inner($message);
            $changed = $changed || $mapped !== $message;
            $newFailures[] = $mapped === $message ? $stamp : new DispatchOnFailureStamp($mapped);
        }
        unset($path[$id]);
        if (!$changed) {
            return $memo[$id] = $envelope;
        }
        $result = $envelope;
        if ([] !== $chains) {
            $result = $result->withoutAll(ChainStamp::class)->with(...$newChains);
        }
        if ([] !== $failures) {
            $result = $result->withoutAll(DispatchOnFailureStamp::class)->with(...$newFailures);
        }

        return $memo[$id] = $result;
    }
}
