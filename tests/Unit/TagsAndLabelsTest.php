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
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Mime\Email;
use Vivace\MessengerInsightBundle\Attribute\Label;
use Vivace\MessengerInsightBundle\Attribute\Tags as TagsAttribute;
use Vivace\MessengerInsightBundle\Integration\NativeMessageMetadata;
use Vivace\MessengerInsightBundle\Metadata\LabelResolverInterface;
use Vivace\MessengerInsightBundle\Metadata\MailerOptions;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Metadata\TagResolverInterface;
use Vivace\MessengerInsightBundle\Metadata\Tags;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\NullDataRedactor;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

#[Label('Rechnung {invoiceId} für {customer[name]}')]
#[TagsAttribute('invoice', 'invoice:export')]
final class LabeledMessage
{
    /** @param array{name: string} $customer */
    public function __construct(public int $invoiceId = 42, public array $customer = ['name' => 'ACME'])
    {
    }
}
#[Label('Broken {missing}')]
final class BrokenLabelMessage
{
}
final class StringableMessage implements \Stringable
{
    public function __toString(): string
    {
        return 'stringable label';
    }
}

/**
 * Labels and tags.
 *
 * Proves [test-plan/TM-106]
 */
final class TagsAndLabelsTest extends TestCase
{
    public function testTagRulesAndPath(): void
    {
        self::assertTrue(Tags::isValid('schedule:default:report', 64));
        self::assertFalse(Tags::isValid('Upper', 64), 'case sensitive, lowercase only');
        self::assertFalse(Tags::isValid('a::b', 64));
        self::assertFalse(Tags::isValid(str_repeat('a', 65), 64));
        [$tags, $rejected] = Tags::normalize(['b', 'a', 'b', 'BAD', 'c', 'd'], 3, 64);
        self::assertSame(['b', 'a', 'c'], $tags, 'first occurrence wins, limit applied');
        self::assertSame(2, $rejected);
        self::assertSame('|schedule|schedule:default|schedule:default:report|mail|', Tags::path(['schedule:default:report', 'mail', 'schedule']));
        self::assertSame('', Tags::path([]));
    }

    public function testLabelPriorities(): void
    {
        $resolver = $this->resolver();
        self::assertSame('explicit', $resolver->resolve(new Envelope(new LabeledMessage(), [new LabelStamp('explicit')]), 'async', null)['label']);
        self::assertSame('Rechnung 42 für ACME', $resolver->resolve(new Envelope(new LabeledMessage()), 'async', null)['label'], 'attribute with PropertyAccess placeholders');
        self::assertNull($resolver->resolve(new Envelope(new BrokenLabelMessage()), 'async', null)['label'], 'failing placeholder: fail-open, no label');
        self::assertSame('stringable label', $resolver->resolve(new Envelope(new StringableMessage()), null, null)['label']);
        $withResolver = $this->resolver(labelResolvers: [new class implements LabelResolverInterface {
            public function resolve(Envelope $envelope): ?string
            {
                throw new \RuntimeException('isolated');
            }
        }, new class implements LabelResolverInterface {
            public function resolve(Envelope $envelope): string
            {
                return 'from resolver';
            }
        }]);
        self::assertSame('from resolver', $withResolver->resolve(new Envelope(new StringableMessage()), null, null)['label'], 'resolver before Stringable, failures isolated');
        self::assertSame(1, $withResolver->resolverFailures);
    }

    public function testLabelIsRedactedAndLimited(): void
    {
        $resolver = $this->resolver(redactor: new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                return CaptureType::Label === $context->type && \is_string($data) ? str_repeat('x', 900) : $data;
            }
        });
        self::assertSame(500, mb_strlen((string) $resolver->resolve(new Envelope(new LabeledMessage()), null, null)['label']));
        $failing = $this->resolver(redactor: new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                throw new \RuntimeException('no');
            }
        });
        $result = $failing->resolve(new Envelope(new LabeledMessage(), [new TagsStamp('x')]), null, null);
        self::assertNull($result['label'], 'redaction failure omits the label');
        self::assertSame([], $result['tags'], 'redaction failure omits the tags');
    }

    public function testTagSourcesAreMergedInPriorityOrder(): void
    {
        $resolver = $this->resolver(tagResolvers: [new class implements TagResolverInterface {
            public function resolve(Envelope $envelope): iterable
            {
                yield 'from-resolver';
                yield 'invoice';
            }
        }]);
        $tags = $resolver->resolve(new Envelope(new LabeledMessage(), [new TagsStamp('explicit', 'INVALID')]), null, null, ['technical'])['tags'];
        self::assertSame(['explicit', 'technical', 'invoice', 'invoice:export', 'from-resolver'], $tags);
        self::assertSame(1, $resolver->rejectedTags);
    }

    public function testMailAndConsoleIntegration(): void
    {
        $email = (new Email())->from('a@example.org')->to('b@example.org', 'c@example.org')->subject('Ihre Rechnung')->text('body');
        $email->getHeaders()->add(new TagHeader('invoice'));
        $email->getHeaders()->add(new TagHeader('Bad Tag'));
        $result = $this->resolver()->resolve(new Envelope(new SendEmailMessage($email)), 'async', null);
        self::assertSame('Ihre Rechnung (2 recipients)', $result['label'], 'subject and count, no address by default');
        self::assertSame(['mail', 'mail:invoice'], $result['tags'], 'X-Tag validated as mail:<value>');
        $withAddresses = new NativeMessageMetadata(new MailerOptions(recipientInLabel: true));
        self::assertStringContainsString('to: b@example.org, c@example.org', (string) $withAddresses->label(new SendEmailMessage($email)));
        self::assertNull((new NativeMessageMetadata(new MailerOptions(enabled: false)))->label(new SendEmailMessage($email)));
        self::assertSame('RunCommandMessage: cache:clear', $this->resolver()->resolve(new Envelope(new RunCommandMessage('cache:clear --env=prod')), null, null)['label'], 'command name only');
    }

    /**
     * Marker test: secret argument and option values never reach the default command label; only a reliably
     * determinable command name, otherwise the constant fallback without input data.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function commandInputs(): iterable
    {
        yield 'option value' => ['app:import --token=SECRET-token-1', 'RunCommandMessage: app:import'];
        yield 'separate option value' => ['app:import --password SECRET-pw arg', 'RunCommandMessage: app:import'];
        yield 'argument' => ['app:user:create SECRET-user SECRET-mail@example.org', 'RunCommandMessage: app:user:create'];
        yield 'quoted argument' => ['app:run "SECRET quoted value"', 'RunCommandMessage: app:run'];
        yield 'command only' => ['cache:clear', 'RunCommandMessage: cache:clear'];
        yield 'leading global option: not reliable' => ['--env=SECRET-env app:import', 'RunCommandMessage'];
        yield 'leading short option: not reliable' => ['-e SECRET-env app:import', 'RunCommandMessage'];
        yield 'quoted command: not reliable' => ['"app:import SECRET"', 'RunCommandMessage'];
        yield 'empty input' => ['', 'RunCommandMessage'];
        yield 'token-like first word with symbols' => ['SECRET=abc app:import', 'RunCommandMessage'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('commandInputs')]
    public function testCommandLabelContainsOnlyTheCommandName(string $input, string $expected): void
    {
        $label = $this->resolver()->resolve(new Envelope(new RunCommandMessage($input)), 'async', null)['label'];
        self::assertSame($expected, $label);
        self::assertStringNotContainsString('SECRET', (string) $label);
    }

    public function testFailingResolversAndAFailingLoggerKeepTheRemainingMetadata(): void
    {
        $labelResolver = new class implements LabelResolverInterface {
            public function resolve(Envelope $envelope): ?string
            {
                throw new \RuntimeException('label resolver down');
            }
        };
        $tagResolver = new class implements TagResolverInterface {
            public function resolve(Envelope $envelope): iterable
            {
                throw new \RuntimeException('tag resolver down');
            }
        };
        $logger = new class extends \Psr\Log\AbstractLogger {
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                throw new \RuntimeException('logger down');
            }
        };
        $resolver = new MetadataResolver(new Redaction(new NullDataRedactor()), new Limits(), new NativeMessageMetadata(), [$labelResolver], [$tagResolver], $logger);
        $result = $resolver->resolve(new Envelope(new RunCommandMessage('app:import --x=1'), [new TagsStamp('import')]), 'async', null);
        self::assertSame('RunCommandMessage: app:import', $result['label'], 'next label source');
        self::assertSame(['import'], $result['tags']);
        self::assertSame(2, $resolver->resolverFailures);
    }

    public function testTagsAreRedactedBeforeTheyAreStored(): void
    {
        $redactor = new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                if (CaptureType::Tags !== $context->type || !\is_array($data)) {
                    return $data;
                }

                return array_values(array_filter($data, static fn (mixed $t): bool => !\is_string($t) || !str_starts_with($t, 'customer:')));
            }
        };
        $tags = $this->resolver($redactor)->resolve(new Envelope(new \stdClass(), [new TagsStamp('customer:4711', 'invoice')]), null, null)['tags'];
        self::assertSame(['invoice'], $tags, 'the redacted tag list is stored (audit mutation Z4)');
    }

    public function testAppSpecificCommandLabelThroughAResolverIsRedactedAndLimited(): void
    {
        $resolver = new class implements LabelResolverInterface {
            public function resolve(Envelope $envelope): ?string
            {
                $message = $envelope->getMessage();

                return $message instanceof RunCommandMessage ? 'Import '.$message->input.' '.str_repeat('x', 600) : null;
            }
        };
        $redactor = new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                return \is_string($data) ? preg_replace('/--token=\S+/', '--token=***', $data) : $data;
            }
        };
        $label = (string) $this->resolver($redactor, [$resolver])->resolve(new Envelope(new RunCommandMessage('app:import --token=SECRET-1')), 'async', null)['label'];
        self::assertStringStartsWith('Import app:import --token=***', $label);
        self::assertSame(500, mb_strlen($label), 'label limit');
    }

    /**
     * @param iterable<LabelResolverInterface> $labelResolvers
     * @param iterable<TagResolverInterface>   $tagResolvers
     */
    private function resolver(?DataRedactorInterface $redactor = null, iterable $labelResolvers = [], iterable $tagResolvers = []): MetadataResolver
    {
        return new MetadataResolver(new Redaction($redactor ?? new NullDataRedactor()), new Limits(), new NativeMessageMetadata(), $labelResolvers, $tagResolvers);
    }
}
