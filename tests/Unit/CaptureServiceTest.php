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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;
use Vivace\MessengerInsightBundle\Privacy\NullDataRedactor;
use Vivace\MessengerInsightBundle\Privacy\Redaction;

final class CaptureFixture
{
    public function __construct(public string $secret = 'SECRET-x', public string $name = 'n')
    {
    }
}

/**
 * Capture and redaction.
 *
 * Proves [test-plan/TM-05, TM-20, TM-21]
 */
final class CaptureServiceTest extends TestCase
{
    public function testPayloadIsRedactedBeforeNormalizationAndLimited(): void
    {
        $capture = new CaptureService(new Redaction($this->masking()), new Limits(payloadBytes: 1024));
        $payload = $capture->payload(new CaptureFixture(), new CaptureContext(CaptureType::Payload, CaptureFixture::class));
        self::assertSame(['@class' => CaptureFixture::class, 'secret' => '***', 'name' => 'n'], $payload);
        $big = $capture->payload(new CaptureFixture('x', str_repeat('a', 5000)), new CaptureContext(CaptureType::Payload));
        self::assertIsArray($big);
        self::assertTrue($big['@truncated'] ?? false, 'truncation recognizable');
    }

    public function testRedactorFailureOmitsTheData(): void
    {
        $capture = new CaptureService(new Redaction(new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                throw new \RuntimeException('down');
            }
        }), new Limits());
        self::assertNull($capture->payload(new CaptureFixture(), new CaptureContext(CaptureType::Payload)));
        self::assertNull($capture->handlerResult(['secret' => 'x'], new CaptureContext(CaptureType::HandlerResult)));
        $error = $capture->error(new \RuntimeException('SECRET-message'), new CaptureContext(CaptureType::Exception));
        self::assertSame(\RuntimeException::class, $error['class']);
        self::assertNull($error['message'], 'never stored unfiltered');
        self::assertSame(['redaction_failed' => true], $error['details']);
        self::assertSame(3, $capture->omitted);
    }

    public function testErrorDetailsWithoutArgumentsAndWithLimits(): void
    {
        $capture = new CaptureService(new Redaction($this->masking()), new Limits(errorMessageBytes: 20, stacktraceFrames: 2));
        $inner = $this->deepException(5, 'SECRET-abc and more text that is long');
        $second = new \LogicException('second');
        $error = $capture->error(new HandlerFailedException(new Envelope(new \stdClass()), ['App\\A::__invoke' => $inner, 'App\\B::__invoke' => $second]), new CaptureContext(CaptureType::Exception));
        self::assertSame(\DomainException::class, $error['class'], 'first inner exception is the main error');
        self::assertNotNull($error['message']);
        self::assertStringNotContainsString('SECRET', $error['message']);
        self::assertLessThanOrEqual(20, \strlen($error['message']));
        $details = $error['details'];
        self::assertIsArray($details);
        $frames = $details['frames'] ?? null;
        self::assertIsArray($frames);
        self::assertCount(2, $frames);
        self::assertTrue($details['frames_truncated']);
        foreach ($frames as $frame) {
            self::assertIsArray($frame);
            self::assertArrayNotHasKey('args', $frame);
        }
        self::assertSame([['handler' => 'App\\B::__invoke', 'class' => \LogicException::class]], $details['handlers']);
        $noStack = (new CaptureService(new Redaction(new NullDataRedactor()), new Limits(), false))->error($inner, new CaptureContext(CaptureType::Exception));
        self::assertArrayNotHasKey('frames', (array) $noStack['details']);
    }

    /**
     * Small error limits incl. every truncation mark; the encoded details (journal JSON storage encoding) stay
     * within error_details_bytes, the message within error_message_bytes, paths are cut visibly.
     */
    public function testSmallErrorLimitsKeepEveryMarkWithinTheEncodedLimit(): void
    {
        $capture = new CaptureService(new Redaction(new NullDataRedactor()), new Limits(errorMessageBytes: 16, stacktraceFrames: 1, errorDetailsBytes: 400));
        $deep = static function (int $depth) use (&$deep): \RuntimeException {
            return 0 === $depth ? new \RuntimeException(str_repeat('ä', 50)) : $deep($depth - 1);
        };
        $error = $capture->error($deep(5), new CaptureContext(CaptureType::Exception));
        self::assertNotNull($error['message']);
        self::assertLessThanOrEqual(16, \strlen($error['message']));
        self::assertStringEndsWith('...', $error['message']);
        self::assertNotNull($error['details']);
        $encoded = Normalizer::encode($error['details']);
        self::assertNotNull($encoded);
        self::assertLessThanOrEqual(400, \strlen($encoded), 'encoded details within the limit');
        self::assertStringContainsString(Normalizer::TRUNCATED, $encoded, 'cut of the details document marked');
        $frames = (new CaptureService(new Redaction(new NullDataRedactor()), new Limits(stacktraceFrames: 1)))->error($deep(5), new CaptureContext(CaptureType::Exception))['details'];
        self::assertTrue($frames['frames_truncated'] ?? false, 'frame limit marked (independent of path lengths)');

        $long = new \RuntimeException('x');
        $file = new \ReflectionProperty(\Exception::class, 'file');
        $file->setValue($long, '/'.str_repeat('p', 1_100).'.php');
        $details = (new CaptureService(new Redaction(new NullDataRedactor()), new Limits()))->error($long, new CaptureContext(CaptureType::Exception))['details'];
        self::assertIsArray($details);
        self::assertIsString($details['file'] ?? null);
        self::assertSame(1_024, mb_strlen($details['file']), 'path within 1 024 characters');
        self::assertStringEndsWith('...', $details['file'], 'path cut marked');
    }

    public function testHandlerResultLimit(): void
    {
        $capture = new CaptureService(new Redaction(new NullDataRedactor()), new Limits(handlerResultBytes: 512));
        $result = $capture->handlerResult(array_fill(0, 100, 'value'), new CaptureContext(CaptureType::HandlerResult));
        self::assertNotNull($result);
        self::assertTrue($result['truncated']);
        self::assertSame(['value' => 42, 'truncated' => false], $capture->handlerResult(42, new CaptureContext(CaptureType::HandlerResult)));
    }

    private function masking(): DataRedactorInterface
    {
        return new class implements DataRedactorInterface {
            public function redact(mixed $data, CaptureContext $context): mixed
            {
                if ($data instanceof CaptureFixture) {
                    return ['@class' => CaptureFixture::class, 'secret' => '***', 'name' => $data->name];
                }
                if (\is_array($data) && isset($data['message']) && \is_string($data['message'])) {
                    $data['message'] = preg_replace('/SECRET-\w+/', '***', $data['message']);
                }

                return $data;
            }
        };
    }

    private function deepException(int $depth, string $message): \DomainException
    {
        if (0 === $depth) {
            return new \DomainException($message);
        }

        return $this->deepException($depth - 1, $message);
    }
}
