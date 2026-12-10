<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Metadata;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Vivace\MessengerInsightBundle\Attribute\Label as LabelAttribute;
use Vivace\MessengerInsightBundle\Attribute\Tags as TagsAttribute;
use Vivace\MessengerInsightBundle\Integration\NativeMessageMetadata;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\ImportedMetadataStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

/**
 * Label and tag sources with their decided priorities:
 *  - label: explicit LabelStamp, Label attribute (also parents/interfaces, cached per class), individual resolvers,
 *    native integration (mail, console), Stringable message and, as the lowest source, the label imported from an
 *    accepting interop transport [tech-decisions/TD-077]. Placeholders via PropertyAccess, fail-open.
 *  - tags: explicit dispatch tags first, then technical tags, attribute tags, resolver tags, integration tags and
 *    finally suitable imported interop tags (never reserved ones); validated, deduplicated, limited.
 * The redactor runs on labels and tags before they are stored or published; failures omit the data.
 *
 * @internal
 */
final class MetadataResolver
{
    /** @var array<class-string, array{label: ?string, tags: list<string>}> */
    private array $attributes = [];
    private readonly PropertyAccessorInterface $accessor;
    public int $resolverFailures = 0;
    public int $rejectedTags = 0;
    /** business tags in a reserved technical range that were dropped [tech-decisions/TD-110] */
    public int $reservedTagsRejected = 0;

    /**
     * @param iterable<LabelResolverInterface> $labelResolvers
     * @param iterable<TagResolverInterface>   $tagResolvers
     */
    public function __construct(
        private readonly Redaction $redaction,
        private readonly Limits $limits,
        private readonly NativeMessageMetadata $native = new NativeMessageMetadata(),
        private readonly iterable $labelResolvers = [],
        private readonly iterable $tagResolvers = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->accessor = PropertyAccess::createPropertyAccessorBuilder()->disableExceptionOnInvalidIndex()->getPropertyAccessor();
    }

    /**
     * @param list<string> $technicalTags tags set by Insight itself (e.g. scheduler, manual retry; later stages)
     *
     * @return array{label: ?string, tags: list<string>}
     */
    public function resolve(Envelope $envelope, ?string $transport, ?string $bus, array $technicalTags = []): array
    {
        $message = $envelope->getMessage();

        return [
            'label' => $this->label($envelope, $message, $transport, $bus),
            'tags' => $this->tags($envelope, $message, $transport, $bus, $technicalTags),
        ];
    }

    private function label(Envelope $envelope, object $message, ?string $transport, ?string $bus): ?string
    {
        $label = $envelope->last(LabelStamp::class)?->label;
        if (null !== $label && '' === trim($label)) {
            $label = null; // an empty stamp is no label source: the next source applies
        }
        $label ??= $this->attributeLabel($message);
        $label ??= $this->resolverLabel($envelope);
        $label ??= $this->native->label($message);
        if (null === $label && $message instanceof \Stringable) {
            try {
                $label = (string) $message;
            } catch (\Throwable) {
                ++$this->resolverFailures;
            }
        }
        if (null === $label || '' === trim($label)) {
            $label = $envelope->last(ImportedMetadataStamp::class)?->label; // lowest priority [tech-decisions/TD-077]
        }
        if (null === $label || '' === trim($label)) {
            return null;
        }
        [$ok, $redacted] = $this->redaction->redact($label, new CaptureContext(CaptureType::Label, $message::class, null, $transport, $bus));
        if (!$ok || !\is_string($redacted) || '' === trim($redacted)) {
            return null;
        }

        return mb_substr(trim(mb_scrub($redacted, 'UTF-8')), 0, $this->limits->labelLength); // valid UTF-8
    }

    /**
     * @param list<string> $technicalTags
     *
     * @return list<string>
     */
    private function tags(Envelope $envelope, object $message, ?string $transport, ?string $bus, array $technicalTags): array
    {
        // business sources (TagsStamp, attributes, resolvers) never produce reserved technical tags; technical
        // tags come only from the responsible integration (passed by the caller, mailer integration)
        $stampTags = [];
        foreach ($envelope->all(TagsStamp::class) as $stamp) {
            array_push($stampTags, ...$stamp->tags);
        }
        $resolverTags = [];
        foreach ($this->tagResolvers as $resolver) {
            try {
                foreach ($resolver->resolve($envelope) as $tag) {
                    $resolverTags[] = $tag;
                }
            } catch (\Throwable $e) {
                ++$this->resolverFailures;
                $this->warn('Messenger Insight tag resolver failed.', $resolver, $e);
            }
        }
        $native = $this->native->tags($message);
        $technical = [...$technicalTags, ...$native];
        // source order unchanged: explicit stamp, technical, attribute, resolver, integration
        $imported = $envelope->last(ImportedMetadataStamp::class)->tags ?? [];
        $candidates = [...$this->business($stampTags), ...$technicalTags, ...$this->business($this->attributes($message::class)['tags']), ...$this->business($resolverTags), ...$native, ...$this->business($imported)];
        if ([] === $candidates) {
            return [];
        }
        [$ok, $redacted] = $this->redaction->redact($candidates, new CaptureContext(CaptureType::Tags, $message::class, null, $transport, $bus));
        if (!$ok || !is_iterable($redacted)) {
            return [];
        }
        // after redaction, before the limit (normalize() validates but never transforms): a reserved tag stays only
        // when a technical source produced exactly it, so a redactor cannot create one and no regular tag loses its slot
        $filtered = [];
        foreach ($redacted as $tag) {
            if (\is_string($tag) && Tags::isReserved($tag) && !\in_array($tag, $technical, true)) {
                ++$this->reservedTagsRejected;
                continue;
            }
            $filtered[] = $tag;
        }
        [$tags, $rejected] = Tags::normalize($filtered, $this->limits->maxTags, $this->limits->tagLength);
        $this->rejectedTags += $rejected;

        return $tags;
    }

    /**
     * @param array<mixed> $tags
     *
     * @return list<mixed> business tags without reserved technical tags [tech-decisions/TD-110]
     */
    private function business(array $tags): array
    {
        $result = [];
        foreach ($tags as $tag) {
            if (\is_string($tag) && Tags::isReserved($tag)) {
                ++$this->reservedTagsRejected;
                continue;
            }
            $result[] = $tag;
        }

        return $result;
    }

    private function warn(string $message, object $resolver, \Throwable $e): void
    {
        try {
            $this->logger?->warning($message, ['resolver' => $resolver::class, 'error_category' => $e::class]);
        } catch (\Throwable) {
            // a failing logger never changes label, tags or the business processing
        }
    }

    private function attributeLabel(object $message): ?string
    {
        $template = $this->attributes($message::class)['label'];
        if (null === $template) {
            return null;
        }
        $failed = false;
        $label = preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_.\[\]]*)\}/', function (array $match) use ($message, &$failed): string {
            try {
                $value = $this->accessor->getValue($message, $match[1]);
            } catch (\Throwable) {
                $failed = true;

                return '';
            }
            if (\is_scalar($value) || $value instanceof \Stringable) {
                return (string) $value;
            }
            if ($value instanceof \BackedEnum) {
                return (string) $value->value;
            }
            $failed = true;

            return '';
        }, $template);

        return $failed || null === $label ? null : $label;
    }

    private function resolverLabel(Envelope $envelope): ?string
    {
        foreach ($this->labelResolvers as $resolver) {
            try {
                $label = $resolver->resolve($envelope);
            } catch (\Throwable $e) {
                ++$this->resolverFailures;
                $this->warn('Messenger Insight label resolver failed.', $resolver, $e);
                continue;
            }
            if (null !== $label && '' !== trim($label)) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Label and tag attributes of the class, its parents and interfaces (in this order), cached per class.
     *
     * @param class-string $class
     *
     * @return array{label: ?string, tags: list<string>}
     */
    private function attributes(string $class): array
    {
        if (isset($this->attributes[$class])) {
            return $this->attributes[$class];
        }
        $label = null;
        $tags = [];
        foreach (ClassHierarchy::of($class) as $reflection) {
            foreach ($reflection->getAttributes(LabelAttribute::class) as $attribute) {
                $label ??= $attribute->newInstance()->template;
            }
            foreach ($reflection->getAttributes(TagsAttribute::class) as $attribute) {
                array_push($tags, ...$attribute->newInstance()->tags);
            }
        }

        return $this->attributes[$class] = ['label' => $label, 'tags' => $tags];
    }
}
