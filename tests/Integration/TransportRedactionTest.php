<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Mime\Email;
use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
use Vivace\MessengerInsightBundle\Stamp\TagsStamp;
use Vivace\MessengerInsightBundle\Tests\Support\InsightNames;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\PolicyMessage;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;

/**
 * Transport redaction and header integration of labels and tags: marker data never reaches a stored transport row
 * unfiltered,
 * neither in native stamps nor in interop headers; a redactor failure removes the value; reserved technical tags never
 * come from business sources or headers; mail and command metadata cross the boundary without addresses or arguments.
 *
 * Proves [test-plan/TM-26, TM-29, TM-34]
 */
final class TransportRedactionTest extends InsightTestCase
{
    public function testNativeRowsCarryOnlyRedactedLabelsAndTagsAlsoOnRetryAndFailure(): void
    {
        $this->app(['pol_native' => ['dsn' => self::dsn('pol_native'), 'retry_strategy' => ['max_retries' => 1, 'delay' => 0, 'jitter' => 0]]], [], ['pol_native']);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('r1', failTimes: 2), [new LabelStamp('Order SECRET-iban42'), new TagsStamp('billing', 'retry:manual', 'schedule:nightly'), new TagsStamp('billing', 'customer')]));
        $this->assertStored('pol_native', ['Order ***', 'billing', 'customer'], ['SECRET-iban42', 'retry:manual', 'schedule:nightly']);
        $this->consume(['pol_native']); // retry row written by the worker
        $this->assertStored('pol_native', ['Order ***'], ['SECRET-iban42']);
        $this->consume(['pol_native']); // failure transport row
        $this->assertStored('failed', ['Order ***'], ['SECRET-iban42', 'retry:manual']);
        $rows = $this->executions();
        self::assertSame(['Order ***', 'Order ***'], self::col($rows, 'label'));
        self::assertSame(['billing', 'customer'], self::a($rows[0], 'tags'));
        $diagnostics = $this->service('vivace_messenger_insight.transport.diagnostics');
        \assert($diagnostics instanceof TransportDiagnostics);
        self::assertSame(2, $diagnostics->reservedTagsRejected, 'reserved tags of a business tag stamp are removed at the source');
    }

    public function testARedactorFailureRemovesTheLabelInsteadOfSendingItUnfiltered(): void
    {
        $this->app(['pol_native' => ['dsn' => self::dsn('pol_native')]], [], ['pol_native']);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('r2'), [new LabelStamp('Order SECRET-x REDACTOR-FAIL'), new TagsStamp('billing')]));
        $this->assertStored('pol_native', ['billing'], ['REDACTOR-FAIL', 'SECRET-x', 'LabelStamp']);
        $this->consume(['pol_native']);
        self::assertNull(self::s($this->executions()[0], 'label'));
    }

    public function testLabelAndTagHeadersAreExportedRedactedAndImportedAsTheLowestSource(): void
    {
        $this->app(['pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer']], [
            'pol_interop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true, 'export_labels' => true, 'import_labels' => true, 'export_tags' => true, 'import_tags' => true]],
        ], ['pol_interop']);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('r3'), [new LabelStamp('Invoice SECRET-iban'), new TagsStamp('billing', 'manual')]));
        $headers = $this->headers('pol_interop');
        self::assertSame('Invoice ***', $headers['x-insight-label'] ?? null);
        self::assertSame('["billing"]', $headers['x-insight-tags'] ?? null, 'reserved tags never exported from a business source');
        $this->assertStored('pol_interop', [], ['SECRET-iban', InsightNames::stampNamespace()]);
        $this->consume(['pol_interop']);
        $row = $this->executions()[0];
        self::assertSame('Invoice ***', self::s($row, 'label'), 'the imported label is the only label source here');
        self::assertSame(['billing'], self::a($row, 'tags'));
    }

    public function testHeadersOfANonImportingTransportAreNotTakenOver(): void
    {
        $this->app(['pol_interop' => ['dsn' => self::dsn('pol_interop'), 'serializer' => 'messenger.transport.interop_serializer']], [
            'pol_interop' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true, 'export_labels' => true, 'export_tags' => true]],
        ], ['pol_interop']);
        $this->bus()->dispatch(new Envelope(new PolicyMessage('r4'), [new LabelStamp('exported only'), new TagsStamp('billing')]));
        self::assertSame('exported only', $this->headers('pol_interop')['x-insight-label'] ?? null);
        $this->consume(['pol_interop']);
        $row = $this->executions()[0];
        self::assertNull(self::s($row, 'label'), 'import of labels is a separate opt-in');
        self::assertSame([], self::a($row, 'tags'));
    }

    public function testMailMetadataCrossesTheBoundaryWithoutAddressesAndIsReconstructedLocally(): void
    {
        $this->app(['pol_mail' => ['dsn' => self::dsn('pol_mail'), 'serializer' => 'mi_test.interop_php_serializer']], [
            'pol_mail' => ['stamp_mode' => 'interop', 'interop' => ['accept_headers' => true, 'export_labels' => true, 'import_labels' => true, 'export_tags' => true, 'import_tags' => true]],
        ], [], [SendEmailMessage::class => ['pol_mail']], ['tracking' => ['capture_payload' => true, 'capture_handler_results' => true]]);
        $email = (new Email())->from('a@example.org')->to('b@example.org', 'c@example.org')->subject('Ihre Rechnung')->text('SECRET body');
        $email->getHeaders()->add(new TagHeader('invoice'));
        $this->bus()->dispatch(new SendEmailMessage($email));
        $headers = $this->headers('pol_mail');
        self::assertSame('Ihre Rechnung (2 recipients)', $headers['x-insight-label'] ?? null, 'subject and count, no address');
        self::assertSame('["mail","mail:invoice"]', $headers['x-insight-tags'] ?? null, 'technical mail tags of the integration are exported');
        $insightHeaders = json_encode(array_filter($headers, static fn (string $name): bool => str_starts_with(strtolower($name), 'x-insight'), \ARRAY_FILTER_USE_KEY)) ?: '';
        $this->assertStored('pol_mail', [], [InsightNames::stampNamespace()]); // the PHP body of the interop serializer carries no Insight stamp
        self::assertStringNotContainsString('@example.org', $insightHeaders);
        $this->consume(['pol_mail']);
        $row = $this->executions()[0];
        self::assertSame('Ihre Rechnung (2 recipients)', self::s($row, 'label'));
        self::assertSame(['mail', 'mail:invoice'], self::a($row, 'tags'), 'reconstructed by the local mail integration, imported reserved tags dropped');
        self::assertNull($row['payload'], 'mail payload never captured');
        $diagnostics = $this->service('vivace_messenger_insight.transport.diagnostics');
        \assert($diagnostics instanceof TransportDiagnostics);
        self::assertArrayHasKey('reserved_tag', $diagnostics->ignoredHeaders, 'the imported mail tags were refused');
    }

    public function testTheCommandLabelCrossesTheBoundaryWithoutArguments(): void
    {
        // RunCommandMessage requires a signing transport (Symfony 8.2): interop inside the native signing chain
        $this->app(['pol_cmd' => ['dsn' => self::dsn('pol_cmd'), 'serializer' => 'mi_test.interop_php_serializer', 'sign' => true], 'failed' => ['dsn' => self::dsn('failed'), 'sign' => true]], [
            'pol_cmd' => ['stamp_mode' => 'interop', 'interop' => ['export_labels' => true]],
        ], [], [RunCommandMessage::class => ['pol_cmd']]);
        $this->bus()->dispatch(new RunCommandMessage('app:import --token=SECRET-token-1 customer@example.org'));
        self::assertSame('RunCommandMessage: app:import', $this->headers('pol_cmd')['x-insight-label'] ?? null, 'command name only');
        $this->consume(['pol_cmd']);
        self::assertSame('RunCommandMessage: app:import', self::s($this->executions()[0], 'label'));
    }

    /**
     * @param array<string, array<string, mixed>> $transports
     * @param array<string, array<string, mixed>> $overrides
     * @param list<string>                        $routing
     * @param array<string, list<string>>         $extraRouting
     * @param array<string, mixed>                $insight
     */
    private function app(array $transports, array $overrides, array $routing, array $extraRouting = [], array $insight = []): void
    {
        $this->bootApp([
            'messenger' => ['transports' => $transports, 'routing' => ([] === $routing ? [] : [PolicyMessage::class => $routing]) + $extraRouting],
            'insight' => ['transports' => ['overrides' => $overrides]] + $insight,
        ]);
    }

    private static function dsn(string $queue): string
    {
        return 'doctrine://default?queue_name='.$queue.'&auto_setup=true';
    }

    /**
     * @param list<string> $present
     * @param list<string> $absent
     */
    private function assertStored(string $queue, array $present, array $absent): void
    {
        $rows = $this->businessConnection()->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ? ORDER BY id DESC', [$queue]);
        self::assertNotSame([], $rows, 'stored row in '.$queue);
        $text = stripslashes((string) self::s($rows[0], 'body'))."\n".(string) self::s($rows[0], 'headers');
        foreach ($present as $needle) {
            self::assertStringContainsString($needle, $text);
        }
        foreach ($absent as $needle) {
            self::assertStringNotContainsString($needle, $text);
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $queue): array
    {
        $json = $this->businessConnection()->fetchOne('SELECT headers FROM messenger_messages WHERE queue_name = ? ORDER BY id DESC', [$queue]);
        $decoded = json_decode(\is_string($json) ? $json : '[]', true);

        return \is_array($decoded) ? self::stringMap($decoded) : [];
    }

    /**
     * @param array<mixed> $decoded
     *
     * @return array<string, string>
     */
    private static function stringMap(array $decoded): array
    {
        $result = [];
        foreach ($decoded as $name => $value) {
            if (\is_scalar($value)) {
                $result[(string) $name] = (string) $value;
            }
        }

        return $result;
    }
}
