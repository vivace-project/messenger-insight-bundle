<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Transport;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\AttemptStamp;
use Vivace\MessengerInsightBundle\Stamp\EnqueueStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\ManualRetryStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Read service for transports, independent of the backend.
 *
 *  - Counts with state and semantics; never an artificial 0 for failures, unknown or unsupported states; successful
 *    counts cached 10 s, failures 5 s.
 *  - Listings always with an explicit limit (default 50, maximum 500), no unbounded scan, no hidden expensive fallback.
 *  - One undecodable message does not break a listing: shown as undecodable, no invented class.
 *  - Payload view only with the global release, normalized, redacted and bounded; nothing is stored.
 *  - Failure transports are read through the native FailedMessageRepository (tolerates unknown classes).
 */
final class QueueInspector
{
    private const int SUMMARY_ERROR_BYTES = 1024;

    public function __construct(
        private readonly TransportRegistry $registry,
        private readonly CaptureService $capture,
        private readonly Redaction $redaction,
        private readonly ?FailedMessageRepository $failures = null,
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly int $countTtl = 10,
        private readonly int $errorTtl = 5,
        private readonly int $listLimit = 50,
        private readonly int $maxListLimit = 500,
        private readonly int $failureLookupLimit = 500,
    ) {
    }

    /**
     * @return list<TransportInfo>
     */
    public function transports(): array
    {
        return $this->registry->all();
    }

    public function transport(string $name): ?TransportInfo
    {
        return $this->registry->get($name);
    }

    public function count(string $transport): CountResult
    {
        $info = $this->registry->get($transport);
        if (null === $info) {
            return new CountResult($transport, CountState::Unknown, null, null, null, false, 'unknown_transport');
        }
        if (!$info->count->isSupported()) {
            $state = match ($info->count->state) {
                Capability::NOT_APPLICABLE => CountState::NotApplicable,
                Capability::UNAVAILABLE => CountState::Unavailable,
                default => CountState::Unsupported,
            };

            return new CountResult($transport, $state, null, $info->countSemantics, null, false, $info->count->reason);
        }
        $key = 'count_'.hash('xxh128', $transport);
        try {
            $item = $this->cache?->getItem($key);
            if (null !== $item && $item->isHit() && \is_array($item->get()) && null !== ($cached = CountResult::fromArray($item->get(), true))) {
                return $cached;
            }
        } catch (\Throwable) {
            $item = null; // the cache is an optimization only
        }
        $object = $this->registry->transport($transport);
        try {
            if (!$object instanceof MessageCountAwareInterface) {
                throw new \LogicException('not count aware');
            }
            $result = new CountResult($transport, CountState::Ok, $object->getMessageCount(), $info->countSemantics, Time::nowMs());
        } catch (\Throwable) {
            $result = new CountResult($transport, CountState::Unavailable, null, $info->countSemantics, Time::nowMs(), false, 'count_failed');
        }
        try {
            if (null !== $item && null !== $this->cache) {
                $item->set($result->toArray());
                $item->expiresAfter(CountState::Ok === $result->state ? $this->countTtl : $this->errorTtl);
                $this->cache->save($item);
            }
        } catch (\Throwable) {
        }

        return $result;
    }

    /**
     * @param ?int $limit null: the configured default (50); otherwise 1 to the configured maximum (≤ 500)
     *
     * @throws \InvalidArgumentException for an invalid limit (invalid limits are handled unambiguously)
     */
    public function list(string $transport, ?int $limit = null): MessageListing
    {
        $limit ??= $this->listLimit;
        if ($limit < 1 || $limit > $this->maxListLimit) {
            throw new \InvalidArgumentException(\sprintf('The listing limit must be between 1 and %d.', $this->maxListLimit));
        }
        $info = $this->registry->get($transport);
        if (null === $info || !$info->list->isSupported()) {
            return new MessageListing($transport, null === $info || Capability::UNAVAILABLE === $info->list->state ? MessageListing::UNAVAILABLE : MessageListing::UNSUPPORTED, [], $limit, false, $info?->list->reason ?? 'unknown_transport');
        }
        try {
            $messages = [];
            foreach ($this->load($info, $limit) as $envelope) {
                $summary = $this->summarize($info, $envelope);
                if (null !== $summary) {
                    $messages[] = $summary;
                }
                if (\count($messages) >= $limit) {
                    break;
                }
            }
        } catch (\Throwable) {
            return new MessageListing($transport, MessageListing::UNAVAILABLE, [], $limit, false, 'listing_failed');
        }

        return new MessageListing($transport, MessageListing::OK, $messages, $limit, \count($messages) >= $limit);
    }

    /**
     * Detail of one message by its canonical native id; null when not found. Non-canonical ids are refused.
     *
     * @throws \InvalidArgumentException for a non-canonical id
     */
    public function find(string $transport, string $id): ?MessageSummary
    {
        $envelope = $this->findEnvelope($transport, $id);

        return null === $envelope ? null : $this->summarize($this->registry->get($transport) ?? throw new \LogicException('unknown transport'), $envelope);
    }

    /**
     * Live payload of one message: only with the global release (allow_payload_view), normalized, redacted and
     * bounded like a captured payload; null when not available. The caller authorizes (payload right).
     *
     * @return array<mixed>|null
     */
    public function payload(string $transport, string $id): ?array
    {
        $info = $this->registry->get($transport);
        if (null === $info || !$info->payload->isSupported()) {
            return null;
        }
        $envelope = $this->findEnvelope($transport, $id);
        if (null === $envelope || MessageIds::undecodable($envelope)) {
            return null;
        }
        $message = $envelope->getMessage();

        return $this->capture->payload($message, new CaptureContext(CaptureType::Payload, $message::class, null, $transport, $envelope->last(BusNameStamp::class)?->getBusName()));
    }

    /**
     * Bounded reverse lookup of failure messages of one trace [tech-decisions/TD-056]: only on request, at most the
     * configured number
     * (≤ 500) of loaded messages per failure transport.
     */
    public function findFailures(string $traceId): FailureLookupResult
    {
        $traceId = strtolower($traceId);
        $matches = [];
        $transports = [];
        $complete = true;
        foreach ($this->registry->all() as $info) {
            if (!$info->isFailureTransport) {
                continue;
            }
            if (!$info->list->isSupported()) {
                $transports[$info->name] = ['state' => 'not_searched', 'loaded' => 0, 'limit_reached' => false, 'reason' => $info->list->reason];
                $complete = false;
                continue;
            }
            $loaded = 0;
            try {
                foreach ($this->load($info, $this->failureLookupLimit) as $envelope) {
                    ++$loaded;
                    $trace = TraceStamp::lastValid($envelope);
                    $id = MessageIds::stored($envelope);
                    if (null !== $trace && $trace->traceId === $traceId && null !== $id) {
                        $matches[] = ['transport' => $info->name, 'id' => $id];
                    }
                    if ($loaded >= $this->failureLookupLimit) {
                        break;
                    }
                }
            } catch (\Throwable) {
                $transports[$info->name] = ['state' => 'failed', 'loaded' => $loaded, 'limit_reached' => false, 'reason' => 'listing_failed'];
                $complete = false;
                continue;
            }
            $limitReached = $loaded >= $this->failureLookupLimit;
            $complete = $complete && !$limitReached;
            $transports[$info->name] = ['state' => 'searched', 'loaded' => $loaded, 'limit_reached' => $limitReached, 'reason' => null];
        }

        return new FailureLookupResult($traceId, $matches, $complete, $transports);
    }

    /**
     * Loads one envelope by its canonical id through the selected receiver; the stored id must equal the requested id.
     *
     * @throws \InvalidArgumentException for a non-canonical id
     */
    private function findEnvelope(string $transport, string $id): ?Envelope
    {
        $info = $this->registry->get($transport);
        if (null === $info || !$info->find->isSupported()) {
            return null;
        }
        if (null !== $info->idFormat && !MessageIds::isCanonical($info->idFormat, $id)) {
            throw new \InvalidArgumentException('The message id is not in the canonical native form.');
        }
        $envelope = $info->isFailureTransport && null !== $this->failures
            ? $this->failures->find($id, $transport)
            : (($object = $this->registry->transport($transport)) instanceof ListableReceiverInterface ? $object->find($id) : null);

        return null !== $envelope && MessageIds::stored($envelope) === $id ? $envelope : null;
    }

    /**
     * @return iterable<Envelope>
     */
    private function load(TransportInfo $info, int $limit): iterable
    {
        if ($info->isFailureTransport && null !== $this->failures) {
            return $this->failures->all($info->name, null, $limit);
        }
        $object = $this->registry->transport($info->name);
        if (!$object instanceof ListableReceiverInterface) {
            throw new \LogicException('not listable');
        }

        return $object->all($limit);
    }

    private function summarize(TransportInfo $info, Envelope $envelope): ?MessageSummary
    {
        try {
            $id = MessageIds::stored($envelope);
            if (null === $id) {
                return null;
            }
            $message = $envelope->getMessage();
            $decodable = !MessageIds::undecodable($envelope);
            $attempt = null;
            foreach (array_reverse($envelope->all(AttemptStamp::class)) as $stamp) {
                if ($stamp->isValid()) {
                    $attempt = $stamp->attempt;
                    break;
                }
            }
            $queued = null;
            foreach (array_reverse($envelope->all(EnqueueStamp::class)) as $stamp) {
                if ($stamp->isValid()) {
                    $queued = $stamp->queuedAtMs;
                    break;
                }
            }
            $error = $envelope->last(ErrorDetailsStamp::class);
            $redelivery = $envelope->last(RedeliveryStamp::class);
            $label = $envelope->last(LabelStamp::class);
            $stamps = [];
            foreach (array_keys($envelope->all()) as $class) {
                $stamps[] = $class; // unknown stamps: class name only
            }
            $manual = $envelope->last(ManualRetryStamp::class);

            return new MessageSummary(
                $id,
                $decodable,
                $decodable ? $message::class : null,
                $label?->label,
                TraceStamp::lastValid($envelope)?->traceId,
                $attempt,
                $redelivery?->getRetryCount(),
                $queued,
                $envelope->last(DelayStamp::class)?->getDelay(),
                $info->isFailureTransport ? $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName() : null,
                null === $error ? null : $error->getExceptionClass(),
                null === $error ? null : $this->errorText($error->getExceptionMessage(), $info->name, $decodable ? $message::class : null),
                null === $redelivery ? null : (int) $redelivery->getRedeliveredAt()->format('Uv'),
                null !== $manual && $manual->isValid(),
                $stamps,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function errorText(string $message, string $transport, ?string $messageClass): ?string
    {
        [$ok, $redacted] = $this->redaction->redact(['message' => $message], new CaptureContext(CaptureType::Exception, $messageClass, null, $transport));
        if (!$ok || !\is_array($redacted) || !\is_string($redacted['message'] ?? null)) {
            return null;
        }
        $text = mb_scrub($redacted['message'], 'UTF-8');

        return \strlen($text) <= self::SUMMARY_ERROR_BYTES ? $text : mb_strcut($text, 0, self::SUMMARY_ERROR_BYTES - 3, 'UTF-8').'...';
    }
}
