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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Inbox\InboxInterface;
use Symfony\Component\Messenger\Middleware\InboxMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Vivace\MessengerInsightBundle\DependencyInjection\InboxObservationPass;
use Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics;
use Vivace\MessengerInsightBundle\Inbox\InboxDiagnostics;
use Vivace\MessengerInsightBundle\Inbox\ObservingInbox;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Stamp\ImportedMetadataStamp;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Service\MaskingRedactor;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

/**
 * Compile-time wiring and read models: the inbox observation keeps
 * the native wiring for an unknown locator structure (controlled fallback), the observer binds only to the current
 * delivery, imported metadata has the lowest priority, the capability report shows mixed trust and serializers.
 */
final class IntegrationPassesTest extends TestCase
{
    public function testAnUnknownInboxLocatorStructureLeavesTheNativeWiringUntouched(): void
    {
        $container = $this->container();
        $container->register('messenger.middleware.inbox', InboxMiddleware::class)->setArguments([new Reference('custom_locator')]);
        $container->register('custom_locator', \stdClass::class);
        (new InboxObservationPass())->process($container);
        self::assertSame(['unsupported_structure', []], $container->getDefinition(InboxObservationPass::DIAGNOSTICS)->getArguments());
        self::assertEquals(new Reference('custom_locator'), $container->getDefinition('messenger.middleware.inbox')->getArgument(0), 'no partial or heuristic wiring');
    }

    public function testALocatorEntryOfUnknownShapeLeavesTheNativeWiringUntouched(): void
    {
        $container = $this->container();
        $container->register('native_locator', ServiceLocator::class)->setArguments([['orders' => new Definition(\stdClass::class)]]);
        $container->register('messenger.middleware.inbox', InboxMiddleware::class)->setArguments([new Reference('native_locator')]);
        (new InboxObservationPass())->process($container);
        self::assertSame(['unsupported_structure', []], $container->getDefinition(InboxObservationPass::DIAGNOSTICS)->getArguments());
        self::assertEquals(new Reference('native_locator'), $container->getDefinition('messenger.middleware.inbox')->getArgument(0));
    }

    /**
     * Reserved tags of business and imported sources are filtered BEFORE the redaction, so a redactor that
     * rewrites tags cannot turn them into look-alikes (filtering only afterwards would let "manual-x" pass).
     */
    public function testReservedTagsAreFilteredBeforeARewritingRedactor(): void
    {
        $rewriting = new class implements \Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface {
            public function redact(mixed $data, \Vivace\MessengerInsightBundle\Privacy\CaptureContext $context): mixed
            {
                return \is_array($data) ? array_map(static fn (mixed $tag): mixed => \is_string($tag) ? $tag.'-x' : $tag, $data) : $data;
            }
        };
        $diagnostics = new \Vivace\MessengerInsightBundle\Transport\TransportDiagnostics();
        $redaction = new \Vivace\MessengerInsightBundle\Transport\TransportRedaction(new Redaction($rewriting), new Limits(), $diagnostics);
        self::assertSame(['billing-x'], $redaction->tags(['billing', 'retry:manual', 'manual'], 'App\Message'), 'transport redaction');
        $resolver = new MetadataResolver(new Redaction($rewriting), new Limits());
        $resolved = $resolver->resolve(new Envelope(new \stdClass(), [new ImportedMetadataStamp(null, ['ext', 'manual', 'schedule:nightly'])]), null, null);
        self::assertSame(['ext-x'], $resolved['tags'], 'imported reserved tags never reach the redactor');
    }

    public function testTheKnownStructureWrapsOnlyTheMiddlewareLocator(): void
    {
        $container = $this->container();
        $container->register('.messenger.transport.orders.inbox', \stdClass::class);
        $container->register('native_locator', ServiceLocator::class)->setArguments([['orders' => new ServiceClosureArgument(new Reference('.messenger.transport.orders.inbox'))]]);
        $container->register('messenger.middleware.inbox', InboxMiddleware::class)->setArguments([new Reference('native_locator'), []]);
        (new InboxObservationPass())->process($container);
        self::assertSame(['active', ['orders']], $container->getDefinition(InboxObservationPass::DIAGNOSTICS)->getArguments());
        $locator = $container->getDefinition('messenger.middleware.inbox')->getArgument(0);
        self::assertInstanceOf(Reference::class, $locator);
        self::assertNotSame('native_locator', (string) $locator);
        self::assertSame(ObservingInbox::class, $container->getDefinition('.vivace_messenger_insight.inbox_observer.orders')->getClass());
        self::assertSame(['orders' => true], array_map(static fn (): bool => true, (array) $container->getDefinition('native_locator')->getArgument(0)), 'the native locator of setup and schema listener stays');
    }

    public function testTheKillSwitchDisablesTheObservation(): void
    {
        $container = $this->container(false);
        $container->register('messenger.middleware.inbox', InboxMiddleware::class)->setArguments([new Reference('native_locator')]);
        (new InboxObservationPass())->process($container);
        self::assertSame('disabled', $container->getDefinition(InboxObservationPass::DIAGNOSTICS)->getArgument(0));
    }

    public function testTheObserverBindsOnlyToTheCurrentDeliveryAndPassesTheNativeResultOn(): void
    {
        $inner = new class implements InboxInterface {
            public bool $result = false;

            public function record(string $consumer, string $messageId): bool
            {
                return $this->result;
            }

            public function forget(string $consumer, string $messageId): void
            {
            }
        };
        $store = new ContextStore();
        $diagnostics = new InboxDiagnostics('active', ['orders']);
        $observer = new ObservingInbox($inner, $store, $diagnostics);
        self::assertFalse($observer->record('orders', 'id-1'), 'no delivery: native result, no skip');
        self::assertSame([0, 0, 1], [...self::observed($diagnostics), $diagnostics->withoutDelivery], 'no delivery: counted separately (review R8)');

        $depth = $store->enter([]);
        $delivery = new DeliveryContext('d', 'orders', 1, null, 1, new TrackingDecision(true, false, false, false));
        $delivery->messageId = 'id-1';
        $delivery->inboxConsumers = ['orders'];
        $store->setDelivery($depth, $delivery);
        self::assertFalse($observer->record('payments', 'id-1'), 'other consumer');
        self::assertFalse($observer->record('orders', 'id-2'), 'other message id');
        self::assertFalse($delivery->inboxDuplicate);
        $delivery->handlerStarted = true;
        self::assertFalse($observer->record('orders', 'id-1'));
        self::assertFalse($delivery->inboxDuplicate, 'a delivery whose handlers already run is never a skip');
        $delivery->handlerStarted = false;
        self::assertFalse($observer->record('orders', 'id-1'));
        self::assertTrue($delivery->inboxDuplicate);
        $inner->result = true;
        self::assertTrue($observer->record('orders', 'id-3'), 'a recorded message passes through untouched');
        self::assertSame([1, 3], self::observed($diagnostics));
    }

    public function testImportedMetadataIsTheLowestSource(): void
    {
        $resolver = new MetadataResolver(new Redaction(new MaskingRedactor()), new Limits());
        $imported = new ImportedMetadataStamp('imported label', ['ext', 'billing', 'manual']);
        $local = $resolver->resolve(new Envelope(new \stdClass(), [new LabelStamp('local label'), new TagsStamp('billing', 'local'), $imported]), null, null);
        self::assertSame('local label', $local['label']);
        self::assertSame(['billing', 'local', 'ext'], $local['tags'], 'local tags first, external ones added, deduplicated, reserved never');
        $only = $resolver->resolve(new Envelope(new \stdClass(), [$imported]), null, null);
        self::assertSame('imported label', $only['label']);
    }

    public function testTheCapabilityReportShowsMixedTrustAndSerializers(): void
    {
        $report = (new IntegrationDiagnostics(null, new InboxDiagnostics(), [
            'in_a' => ['stamp_mode' => 'interop', 'accept_headers' => true],
            'in_b' => ['stamp_mode' => 'interop', 'accept_headers' => false],
            'plain' => ['stamp_mode' => 'native', 'accept_headers' => true],
        ], ['in_a' => InteropSerializer::class, 'in_b' => InteropSerializer::class, 'plain' => 'App\OpaqueSerializer']))->report();
        self::assertTrue($report['mixed_trust']);
        self::assertIsArray($report['transports']);
        self::assertIsArray($report['transports']['plain']);
        self::assertFalse($report['transports']['plain']['accept_headers'], 'acceptance only on interop transports');
        self::assertFalse($report['transports']['plain']['serializer_known'], 'unknown serializer: no policy guarantee');
        self::assertIsArray($report['identity_stamps']);
        self::assertSame([null, 'limited'], [$report['identity_stamps']['enabled'], $report['identity_stamps']['flows']]);
        $single = (new IntegrationDiagnostics(true, new InboxDiagnostics(), ['in_a' => ['stamp_mode' => 'interop', 'accept_headers' => true]], ['in_a' => PhpSerializer::class]))->report();
        self::assertFalse($single['mixed_trust']);
    }

    /**
     * @return array{int, int} duplicates observed, unbound observations
     */
    private static function observed(InboxDiagnostics $diagnostics): array
    {
        return [$diagnostics->duplicatesObserved, $diagnostics->unboundObservations];
    }

    private function container(bool $enabled = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('vivace_messenger_insight.enabled', $enabled);
        $container->setDefinition('vivace_messenger_insight.context_store', new Definition(ContextStore::class));

        return $container;
    }
}
