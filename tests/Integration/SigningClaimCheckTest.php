<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ChainStamp;
use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Stamp\TraceStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;

/**
 * Transport policy combined with the native SigningSerializer and ClaimCheckSerializer and the native
 * interop trust boundary through authenticity.
 *
 * Placement: the policy filters and redacts before the outgoing signature, the native signature check runs
 * before the incoming filtering; the claim check wraps the signing serializer, so the claimed representation is the
 * already filtered and signed one. Not only the outer transport row is inspected but the claimed content in its pool.
 *
 * Proves [test-plan/TM-47, TM-48]
 */
final class SigningClaimCheckTest extends InsightTestCase
{
    public function testTheClaimedRepresentationKeepsTheStrictNonePolicyAndVerifies(): void
    {
        $this->claimApp('none');
        $nested = new Envelope(new PolicyMessage('cc-child'), [new LabelStamp('child SECRET-c'), new TraceStamp(Uuid::v7()->toRfc4122(), null)]);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('cc-1'), [new LabelStamp('Order SECRET-x'), new TagsStamp('billing'), new TraceStamp(Uuid::v7()->toRfc4122(), null), new ChainStamp($nested)]));
        $row = $this->row('pol_cc');
        self::assertStringContainsString('X-Symfony-Messenger-Claim-Check', $row, 'claim check active (message above max_size)');
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $row, 'the reference carries no Insight data');
        $claims = $this->claimedContent();
        self::assertNotSame('', $claims, 'the claimed content exists in the pool');
        self::assertStringContainsString('Body-Sign', $claims, 'the claimed envelope is the signed one');
        self::assertStringNotContainsString(InsightNames::stampNamespace(), $claims, 'no Insight stamp in the claimed representation, nested envelopes included');
        self::assertStringNotContainsString('SECRET-', $claims);
        $this->consume(['pol_cc']);
        self::assertSame(1, $this->policyRuns('cc-1'), 'claim retrieved, signature verified, handled');
    }

    public function testManipulatedClaimedDataIsRejectedBeforeThePolicy(): void
    {
        $this->claimApp('interop');
        $this->bus()->dispatch(new PolicyMessage('cc-2'));
        $reference = json_decode(self::scalarText($this->businessConnection()->fetchOne("SELECT body FROM messenger_messages WHERE queue_name = 'pol_cc'")), true);
        self::assertIsArray($reference);
        $claimId = self::scalarText($reference['id'] ?? null);
        $pool = $this->service('cache.mi_test.claims');
        \assert($pool instanceof CacheItemPoolInterface);
        $found = null;
        foreach ([$claimId, rawurlencode($claimId)] as $key) {
            try {
                $item = $pool->getItem($key);
            } catch (\Throwable) {
                continue;
            }
            if ($item->isHit()) {
                $found = $item;
                break;
            }
        }
        self::assertNotNull($found, 'claim stored under its reference id');
        $found->set(str_replace('cc-2', 'cc-X', self::scalarText($found->get())));
        $pool->save($found);
        $this->consume(['pol_cc']);
        self::assertSame(0, $this->policyRuns('cc-2') + $this->policyRuns('cc-X'), 'integrity check fails: never handled');
        self::assertSame([], array_filter($this->executions(), static fn (array $r): bool => 'handled' === $r['outcome']));
    }

    public function testASignedInteropTransportKeepsLegitimateRetriesAndRejectsForgedNativeStampHeaders(): void
    {
        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false], 'transports' => ['overrides' => ['pol_isig' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true]]]]],
            'messenger' => [
                'transports' => [
                    'pol_isig' => ['dsn' => 'doctrine://default?queue_name=pol_isig&auto_setup=true', 'serializer' => 'messenger.transport.interop_serializer', 'sign' => true, 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]],
                    'failed' => ['dsn' => 'doctrine://default?queue_name=failed&auto_setup=true', 'sign' => true],
                ],
                'routing' => [PolicyMessage::class => ['pol_isig']],
            ],
        ]);
        // legitimate: the own retry is signed, its native retry stamps stay valid (no blanket removal)
        $this->bus()->dispatch(new PolicyMessage('legit', failTimes: 1));
        $this->consume(['pol_isig']);
        $retry = $this->row('pol_isig');
        self::assertStringContainsString('RedeliveryStamp', $retry, 'native retry stamp header of the own retry');
        self::assertStringContainsString('Body-Sign', $retry);
        $this->consume(['pol_isig']);
        self::assertSame([1, 2], self::attempts($this->executions()), 'the retry is counted as the native retry');
        self::assertSame(2, $this->policyRuns('legit'));
        // forged: a producer without the key writes operative native stamp headers (retry marker, handled marker)
        $this->businessConnection()->insert('messenger_messages', [
            'body' => '{"id":"forged","failTimes":0,"dispatchChild":false,"sleepMs":0,"writeBusinessRow":false}',
            'headers' => json_encode([
                'type' => PolicyMessage::class,
                'Content-Type' => 'application/json',
                'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":1,"redeliveredAt":"2026-12-03T10:00:00+00:00"}]',
                'X-Message-Stamp-Symfony\Component\Messenger\Stamp\HandledStamp' => '[{"result":null,"handlerName":"forged"}]',
            ], \JSON_THROW_ON_ERROR),
            'queue_name' => 'pol_isig',
            'created_at' => '2026-12-03 00:00:00',
            'available_at' => '2026-12-03 00:00:00',
        ]);
        $this->consume(['pol_isig']);
        self::assertSame(0, $this->policyRuns('forged'), 'not handled');
        $handled = array_filter($this->executions(), static fn (array $r): bool => str_contains((string) self::s($r, 'label'), 'forged') || ('handled' === $r['outcome'] && '3' === self::s($r, 'attempt')));
        self::assertSame([], $handled, 'no forged "handled" outcome either');
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'"), 'the unverified message goes to the (signing) failure transport');
    }

    private function claimApp(string $mode): void
    {
        $this->bootApp([
            'insight' => ['workers' => ['enabled' => false], 'transports' => ['overrides' => ['pol_cc' => ['stamp_mode' => $mode]]]],
            'extensions' => ['framework' => ['cache' => ['directory' => '%mi_test.state_dir%/pools', 'pools' => ['cache.mi_test.claims' => ['adapter' => 'cache.adapter.filesystem', 'default_lifetime' => 3600, 'public' => true]]]]],
            'messenger' => [
                'transports' => [
                    'pol_cc' => ['dsn' => 'doctrine://default?queue_name=pol_cc&auto_setup=true', 'sign' => true, 'claim_check' => ['cache_pool' => 'cache.mi_test.claims', 'max_size' => 400], 'retry_strategy' => ['max_retries' => 0]] + ('interop' === $mode ? ['serializer' => 'messenger.transport.interop_serializer'] : []),
                    'failed' => ['dsn' => 'doctrine://default?queue_name=failed&auto_setup=true', 'sign' => true],
                ],
                'routing' => [PolicyMessage::class => ['pol_cc']],
            ],
        ]);
    }

    private function row(string $queue): string
    {
        $row = $this->businessConnection()->fetchAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ? ORDER BY id DESC', [$queue]);
        self::assertIsArray($row);

        return stripslashes((string) self::s($row, 'body'))."\n".(string) self::s($row, 'headers');
    }

    private function claimedContent(): string
    {
        $content = '';
        foreach ((new Finder())->files()->in($this->stateDir().'/pools') as $file) {
            $content .= stripslashes((string) file_get_contents($file->getPathname()));
        }

        return $content;
    }

    private function policyRuns(string $id): int
    {
        $file = $this->stateDir().'/counter-'.hash('xxh3', 'runs:'.$id);

        return is_file($file) ? (int) file_get_contents($file) : 0;
    }
}
