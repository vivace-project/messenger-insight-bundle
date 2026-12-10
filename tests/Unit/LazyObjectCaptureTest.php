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
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\CaptureType;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\NullDataRedactor;
use Vivace\MessengerInsightBundle\Privacy\Redaction;

final class LazyCustomer
{
    public function __construct(public int $id = 0, public string $name = '')
    {
    }
}

final readonly class LazyOrderMessage
{
    public function __construct(public int $orderId, public LazyCustomer $customer)
    {
    }
}

/**
 * Opt-in payload capture never initializes an uninitialized lazy
 * object (PHP 8.4 native lazy ghost or proxy, as used for Doctrine entity proxies); otherwise reading it would load the
 * entity on the business connection inside the handler context. The object is shown as uninitialized instead.
 */
final class LazyObjectCaptureTest extends TestCase
{
    public function testUninitializedLazyObjectIsNotLoadedByTheCapture(): void
    {
        $loads = 0;
        $ghost = (new \ReflectionClass(LazyCustomer::class))->newLazyGhost(static function (LazyCustomer $customer) use (&$loads): void {
            ++$loads;
            $customer->__construct(7, 'Loaded Customer');
        });
        $proxy = (new \ReflectionClass(LazyCustomer::class))->newLazyProxy(static function () use (&$loads): LazyCustomer {
            ++$loads;

            return new LazyCustomer(8, 'Proxied Customer');
        });
        $capture = new CaptureService(new Redaction(new NullDataRedactor()), new Limits());
        foreach ([$ghost, $proxy] as $lazy) {
            $payload = $capture->payload(new LazyOrderMessage(42, $lazy), new CaptureContext(CaptureType::Payload, LazyOrderMessage::class));
            $encoded = (string) json_encode($payload);
            self::assertStringNotContainsString('Loaded Customer', $encoded, 'no loaded data');
            self::assertStringNotContainsString('Proxied Customer', $encoded, 'no loaded data');
            self::assertStringContainsString('uninitialized', $encoded, 'shown as uninitialized lazy object');
            self::assertStringContainsString('42', $encoded, 'the rest of the payload is captured');
        }
        self::assertSame(0, $loads, 'no lazy initialization by the capture');
    }

    public function testInitializedLazyObjectIsCapturedNormally(): void
    {
        $ghost = (new \ReflectionClass(LazyCustomer::class))->newLazyGhost(static function (LazyCustomer $customer): void {
            $customer->__construct(7, 'Loaded Customer');
        });
        self::assertSame('Loaded Customer', $ghost->name); // initialized by the application itself
        $payload = (new CaptureService(new Redaction(new NullDataRedactor()), new Limits()))->payload(new LazyOrderMessage(42, $ghost), new CaptureContext(CaptureType::Payload, LazyOrderMessage::class));
        self::assertStringContainsString('Loaded Customer', (string) json_encode($payload));
    }
}
