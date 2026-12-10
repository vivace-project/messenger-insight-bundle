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
use Vivace\MessengerInsightBundle\Metadata\Tags;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

/**
 * Transport redaction of the transportable label and tags stamps: applied to the
 * envelope that is about to be sent, before any sender serializes it (all senders of a dispatch, the outbox storage
 * and the relay), independently of the tracking decision. The journal redaction is no transport guarantee.
 *  - label: only the last label stamp is decisive (the resolver reads the last one); it is redacted, made valid UTF-8
 *    and cut to the label limit; an empty result or a redactor failure removes it (no unfiltered value);
 *  - tags: all tag stamps are merged (as the resolver does), reserved technical tags are removed (business source), the
 *    list is redacted and limited; a redactor failure removes every tag stamp;
 *  - nothing else of the envelope changes: no business payload, no native or foreign stamp (normalization at the source
 *    only for these two Insight stamps).
 * A redactor that returns the value unchanged leaves the stamps untouched.
 *
 * @internal
 */
final class TransportRedaction
{
    public function __construct(
        private readonly Redaction $redaction,
        private readonly Limits $limits,
        private readonly TransportDiagnostics $diagnostics,
    ) {
    }

    public function apply(Envelope $envelope, ?string $bus = null): Envelope
    {
        // envelopes nested in native chain and on-failure stamps travel along
        // a cycle (NestedEnvelopeCycleException) reaches the caller, which then sends no label or tags stamp at all
        return $this->redact(NestedEnvelopes::map($envelope, fn (Envelope $nested): Envelope => $this->redact($nested, $bus)), $bus);
    }

    private function redact(Envelope $envelope, ?string $bus): Envelope
    {
        $label = $envelope->last(LabelStamp::class);
        $tagStamps = $envelope->all(TagsStamp::class);
        if (null === $label && [] === $tagStamps) {
            return $envelope;
        }
        $class = $envelope->getMessage()::class;
        if (null !== $label) {
            $redacted = $this->label($label->label, $class, $bus);
            if ($redacted !== $label->label || \count($envelope->all(LabelStamp::class)) > 1) {
                $envelope = $envelope->withoutAll(LabelStamp::class);
                if (null !== $redacted) {
                    $envelope = $envelope->with(new LabelStamp($redacted));
                    ++$this->diagnostics->redactedForTransport;
                } else {
                    ++$this->diagnostics->droppedForTransport;
                }
            }
        }
        if ([] !== $tagStamps) {
            $tags = [];
            foreach ($tagStamps as $stamp) {
                array_push($tags, ...$stamp->tags);
            }
            $redacted = $this->tags($tags, $class, $bus);
            if ($redacted !== $tags || \count($tagStamps) > 1) {
                $envelope = $envelope->withoutAll(TagsStamp::class);
                if ([] !== $redacted) {
                    $envelope = $envelope->with(new TagsStamp(...$redacted));
                    ++$this->diagnostics->redactedForTransport;
                } else {
                    ++$this->diagnostics->droppedForTransport;
                }
            }
        }

        return $envelope;
    }

    /**
     * Redacted, valid and limited label; null when there is nothing (left) to transport.
     */
    public function label(string $label, string $messageClass, ?string $bus = null, ?string $transport = null): ?string
    {
        if ('' === trim($label)) {
            return null;
        }
        [$ok, $redacted] = $this->redaction->redact($label, new CaptureContext(CaptureType::Label, $messageClass, null, $transport, $bus));
        if (!$ok || !\is_string($redacted) || '' === trim($redacted)) {
            return null;
        }
        $valid = mb_substr(mb_scrub($redacted, 'UTF-8'), 0, $this->limits->labelLength);

        return '' === trim($valid) ? null : $valid;
    }

    /**
     * Redacted, valid and limited business tags without reserved technical tags.
     *
     * @param list<string> $tags
     *
     * @return list<string>
     */
    public function tags(array $tags, string $messageClass, ?string $bus = null, ?string $transport = null): array
    {
        $business = [];
        foreach ($tags as $tag) {
            if (Tags::isReserved($tag)) {
                ++$this->diagnostics->reservedTagsRejected;
                continue;
            }
            $business[] = $tag;
        }
        if ([] === $business) {
            return [];
        }
        [$ok, $redacted] = $this->redaction->redact($business, new CaptureContext(CaptureType::Tags, $messageClass, null, $transport, $bus));
        if (!$ok || !is_iterable($redacted)) {
            return [];
        }
        $candidates = [];
        foreach ($redacted as $tag) {
            if (\is_string($tag) && Tags::isReserved($tag)) {
                ++$this->diagnostics->reservedTagsRejected; // a redactor never creates a reserved tag [tech-decisions/TD-110]
                continue;
            }
            $candidates[] = $tag;
        }

        return Tags::normalize($candidates, $this->limits->maxTags, $this->limits->tagLength)[0];
    }
}
