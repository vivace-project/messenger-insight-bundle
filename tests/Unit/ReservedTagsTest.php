<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Mime\Email;
use Vivace\MessengerInsightBundle\Attribute\Tags as TagsAttribute;
use Vivace\MessengerInsightBundle\Integration\NativeMessageMetadata;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Metadata\TagResolverInterface;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\NullDataRedactor;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

#[TagsAttribute('mail', 'schedule:nightly', 'billing')]
final class FakingTagsMessage
{
}

/**
 * Reserved technical tags (mail, mail:*, schedule, schedule:*, manual, manual:*,
 * retry:manual, retry:manual:*) are only produced by the responsible Insight integration from observed technical
 * information. Ordinary business sources (attributes, TagsStamp, TagResolver) cannot fake them, neither directly nor
 * through a redactor or the normalization; regular business tags are kept. A tag is never proof of its origin.
 */
final class ReservedTagsTest extends TestCase
{
    public function testBusinessSourcesCannotFakeReservedTags(): void
    {
        $resolver = $this->resolver(tagResolvers: [new class implements TagResolverInterface {
            public function resolve(Envelope $envelope): iterable
            {
                yield 'schedule';
                yield 'retry:manual:42';
                yield 'invoice';
            }
        }]);
        $stamp = new TagsStamp('retry:manual', 'manual', 'manual:review', 'mail:fake', 'order');
        $tags = $resolver->resolve(new Envelope(new FakingTagsMessage(), [$stamp]), 'async', null)['tags'];
        self::assertSame(['order', 'billing', 'invoice'], $tags);
        self::assertSame(8, $resolver->reservedTagsRejected, 'stamp 4, attribute 2, resolver 2');
    }

    public function testRegularTagsNextToReservedRootsAreKept(): void
    {
        $tags = $this->resolver()->resolve(new Envelope(new \stdClass(), [new TagsStamp('mailing', 'mail-campaign', 'schedules', 'scheduler-x', 'manually', 'retry', 'retry:auto', 'retry:manual-check')]), null, null)['tags'];
        self::assertSame(['mailing', 'mail-campaign', 'schedules', 'scheduler-x', 'manually', 'retry', 'retry:auto', 'retry:manual-check'], $tags);
    }

    public function testMailerIntegrationKeepsItsTechnicalTagsAndBusinessFakesAreDropped(): void
    {
        $email = (new Email())->from('a@example.org')->to('b@example.org')->subject('S')->text('t');
        $email->getHeaders()->add(new TagHeader('newsletter'));
        $resolver = $this->resolver();
        $tags = $resolver->resolve(new Envelope(new SendEmailMessage($email), [new TagsStamp('mail:fake', 'campaign')]), 'async', null)['tags'];
        self::assertSame(['campaign', 'mail', 'mail:newsletter'], $tags, 'observed mail tags kept, faked mail tag dropped');
        self::assertSame(1, $resolver->reservedTagsRejected);
    }

    public function testTechnicalTagsOfTheCallingIntegrationAreKept(): void
    {
        $tags = $this->resolver()->resolve(new Envelope(new \stdClass(), [new TagsStamp('schedule:fake')]), null, null, ['schedule', 'schedule:nightly'])['tags'];
        self::assertSame(['schedule', 'schedule:nightly'], $tags, 'technical tags passed by the integration stay; the business fake does not');
    }

    /**
     * A redactor or the normalization must not turn a business tag into a reserved one (filter after redaction).
     */
    public function testARedactorCannotCreateAReservedTag(): void
    {
        $resolver = $this->resolver(new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                return \is_array($data) ? array_map(static fn (mixed $t): mixed => match ($t) {
                    'billing' => 'schedule:nightly',
                    'order' => 'manual',
                    default => $t,
                }, $data) : $data;
            }
        });
        $tags = $resolver->resolve(new Envelope(new \stdClass(), [new TagsStamp('billing', 'order', 'invoice')]), null, null)['tags'];
        self::assertSame(['invoice'], $tags);
        self::assertSame(2, $resolver->reservedTagsRejected);
    }

    /**
     * Final mutation run (B8a): reserved business tags are filtered before the redaction, so a redactor never receives
     * them (the filter after the redaction alone would mask a missing first filter).
     */
    public function testReservedBusinessTagsNeverReachTheRedactor(): void
    {
        $seen = new \ArrayObject();
        $resolver = $this->resolver(new class($seen) implements DataRedactorInterface {
            /**
             * @param \ArrayObject<int, mixed> $seen
             */
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function redact(mixed $data, CaptureContext $context): mixed
            {
                foreach (\is_array($data) ? $data : [] as $tag) {
                    $this->seen->append($tag);
                }

                return $data;
            }
        });
        $resolver->resolve(new Envelope(new \stdClass(), [new TagsStamp('manual', 'schedule:x', 'order')]), null, null);
        self::assertSame(['order'], $seen->getArrayCopy());
    }

    public function testARedactorCreatedReservedTagDoesNotTakeTheSlotOfARegularTag(): void
    {
        $resolver = $this->resolver(new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                return \is_array($data) ? array_map(static fn (mixed $t): mixed => 't0' === $t ? 'manual' : $t, $data) : $data;
            }
        });
        $tags = $resolver->resolve(new Envelope(new \stdClass(), [new TagsStamp(...array_map(static fn (int $i): string => 't'.$i, range(0, 10)))]), null, null)['tags'];
        self::assertSame(array_map(static fn (int $i): string => 't'.$i, range(1, 10)), $tags, 'ten regular tags within the limit');
    }

    /**
     * @param iterable<TagResolverInterface> $tagResolvers
     */
    private function resolver(?DataRedactorInterface $redactor = null, iterable $tagResolvers = []): MetadataResolver
    {
        return new MetadataResolver(new Redaction($redactor ?? new NullDataRedactor()), new Limits(), new NativeMessageMetadata(), [], $tagResolvers);
    }
}
