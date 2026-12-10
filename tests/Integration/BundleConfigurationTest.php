<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Vivace\MessengerInsightBundle\Action\ActionFailureIsolationMiddleware;
use Vivace\MessengerInsightBundle\Action\ActionGuardMiddleware;
use Vivace\MessengerInsightBundle\Journal\Execution;
use Vivace\MessengerInsightBundle\Journal\JournalSessionMiddleware;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tracking\DispatchMiddleware;
use Vivace\MessengerInsightBundle\Tracking\TrackingMiddleware;

/**
 * Bundle foundation.
 *
 * Proves [test-plan/TM-01, TM-13, TM-99]
 */
final class BundleConfigurationTest extends InsightTestCase
{
    public function testLimitsCanOnlyBeLowered(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->bootApp(['insight' => ['limits' => ['payload_bytes' => 70000]], 'no_schema' => true]);
    }

    public function testUnknownExcludedClassFailsEarly(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->bootApp(['insight' => ['tracking' => ['exclude' => ['App\\DoesNotExist']]], 'no_schema' => true]);
    }

    public function testKillSwitchKeepsTheMappingAndTheSchemaDetails(): void
    {
        $this->bootApp(['insight' => ['enabled' => false], 'no_schema' => true]);
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        self::assertSame('messenger_execution', $em->getClassMetadata(Execution::class)->getTableName(), 'mapping stays registered');
        self::assertTrue($this->container()->has('vivace_messenger_insight.schema_listener'));
        self::assertFalse($this->container()->has('vivace_messenger_insight.journal.recorder'));
        self::assertFalse($this->container()->has('vivace_messenger_insight.journal.connection'), 'no extra journal connection when disabled');
        $doctrine = $this->service('doctrine');
        \assert($doctrine instanceof \Doctrine\Persistence\ConnectionRegistry);
        self::assertArrayNotHasKey(\Vivace\MessengerInsightBundle\VivaceMessengerInsightBundle::JOURNAL_CONNECTION, $doctrine->getConnectionNames(), 'no derived journal connection prepended when disabled (audit mutation 03b)');
        self::assertFalse($this->container()->has('cache.messenger_insight.reports'), 'no report pool prepended when disabled');
    }

    public function testTheMappingWorksWithTheAutoMappingOfDoctrine(): void
    {
        // auto_mapping is on in a new Symfony application: the bundle must not be mapped a second time
        $this->bootApp(['extensions' => ['doctrine' => ['orm' => ['auto_mapping' => true]]]]);
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        self::assertSame('messenger_execution', $em->getClassMetadata(Execution::class)->getTableName());
    }

    public function testAdminDisabledLeavesTheCoreIntact(): void
    {
        $this->bootApp(['insight' => ['admin' => ['enabled' => false]]]);
        self::assertTrue($this->container()->has('vivace_messenger_insight.dispatch_middleware'));
        $em = $this->service('doctrine.orm.default_entity_manager');
        \assert($em instanceof EntityManagerInterface);
        self::assertSame('messenger_execution', $em->getClassMetadata(Execution::class)->getTableName());
    }

    public function testJournalTimeBudgetsOnlyOnTheJournalConnection(): void
    {
        $this->bootApp();
        $journal = array_map(get_class(...), $this->journalConnection()->getConfiguration()->getMiddlewares());
        $business = array_map(get_class(...), $this->businessConnection()->getConfiguration()->getMiddlewares());
        self::assertContains(JournalSessionMiddleware::class, $journal);
        self::assertNotContains(JournalSessionMiddleware::class, $business);
    }

    public function testMiddlewareOrderOfOtherMiddlewareIsUnchanged(): void
    {
        $this->bootApp(['insight' => ['enabled' => false], 'no_schema' => true]);
        $without = ['default' => $this->middlewares('default'), 'other' => $this->middlewares('other')];
        $this->bootApp(['no_schema' => true]);
        foreach (['default', 'other'] as $bus) {
            $with = $this->middlewares($bus);
            self::assertSame($without[$bus], array_values(array_filter($with, static fn (string $c): bool => !\in_array($c, [DispatchMiddleware::class, TrackingMiddleware::class, ActionGuardMiddleware::class, ActionFailureIsolationMiddleware::class], true))), "relative order of all other middleware unchanged on bus $bus");
            $dispatch = array_search(DispatchMiddleware::class, $with, true);
            $tracking = array_search(TrackingMiddleware::class, $with, true);
            self::assertSame(FailedMessageProcessingMiddleware::class, $with[$dispatch + 1]);
            $send = array_search(SendMessageMiddleware::class, $with, true);
            $chain = array_search(\Symfony\Component\Messenger\Middleware\ChainMiddleware::class, $with, true);
            self::assertGreaterThan($send, $tracking, 'after send_message');
            if (false !== $chain) {
                self::assertGreaterThan($chain, $tracking, 'after chain (native order send_message, inbox, chain kept)');
            }
            self::assertSame(HandleMessageMiddleware::class, $with[$tracking + 1]);
        }
    }

    /**
     * @return list<string>
     */
    private function middlewares(string $bus): array
    {
        $instance = $this->service('mi_test.bus.'.$bus);
        \assert($instance instanceof MessageBus);
        $aggregate = (new \ReflectionProperty(MessageBus::class, 'middlewareAggregate'))->getValue($instance);
        \assert($aggregate instanceof \IteratorAggregate);
        $classes = [];
        foreach ($aggregate as $middleware) {
            \assert(\is_object($middleware));
            $classes[] = $middleware::class;
        }

        return $classes;
    }
}
