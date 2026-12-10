<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Web;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Vivace\MessengerInsightBundle\Tests\Support\BackendClient;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage;

/**
 * Aliases of the same physical target in the backend: the same messages and the same capabilities on both names; a
 * remove opt-in on one alias only disables remove for both (no offer, no bypass through a direct POST, also for the
 * collective role); the action is refused with its reason and nothing changes.
 *
 * Proves [test-plan/TM-71]
 */
final class AliasRightsTest extends InsightTestCase
{
    use BackendClient;

    public function testARemoveOptInOnOneAliasDisablesRemoveForBothInTheBackend(): void
    {
        $this->backend(['workers' => ['enabled' => false], 'transports' => ['overrides' => ['async' => ['allow_remove' => true]]]], ['messenger' => ['transports' => ['async_alias' => ['dsn' => 'doctrine://default?queue_name=async&auto_setup=true']], 'routing' => [ActionMessage::class => 'async']]]);
        $bus = $this->service('mi_test.bus.default');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new ActionMessage('alias'));
        $this->login('admin');
        $pages = [];
        foreach (['async', 'async_alias'] as $name) {
            $pages[$name] = $this->get('/admin/messenger-insight/transports/'.$name);
            self::assertSame(200, $this->httpStatus(), $name);
            self::assertSame(0, $pages[$name]->filter('button[value=remove]')->count(), $name.': no remove offer');
            self::assertStringContainsString('async', $pages[$name]->text(), $name.': the alias is named');
        }
        self::assertSame(
            $pages['async']->filter('table tbody a[href*="/messages/"]')->each(static fn ($a): string => basename((string) $a->attr('href'))),
            $pages['async_alias']->filter('table tbody a[href*="/messages/"]')->each(static fn ($a): string => basename((string) $a->attr('href'))),
            'the same messages under both names',
        );
        $id = $this->businessConnection()->fetchOne("SELECT id FROM messenger_messages WHERE queue_name = 'async'");
        \assert(is_numeric($id));
        $browser = $this->browser;
        \assert(null !== $browser);
        // a direct POST over the other alias with a valid token and the confirmation: refused by the action service
        // a valid token of the operator's session: from the form of the failure transport (same token for every transport)
        $failed = $this->service('messenger.transport.failed');
        \assert($failed instanceof TransportInterface);
        $failed->send(new Envelope(new ActionMessage('failed'), [ErrorDetailsStamp::create(new \DomainException('x')), new SentToFailureTransportStamp('async')]));
        $this->login('operator');
        $form = $this->get('/admin/messenger-insight/transports/failed')->filter('form[action$="/failed/action"] input[name=_token]');
        self::assertSame(1, $form->count(), 'the operator gets the form of the failure transport');
        $token = (string) $form->attr('value');
        foreach (['async', 'async_alias'] as $name) {
            $browser->request('POST', '/admin/messenger-insight/transports/'.$name.'/action', ['operation' => 'remove', 'ids' => [(string) $id], '_token' => $token, 'confirmed' => '1']);
            self::assertSame(303, $this->httpStatus(), $name);
            $result = $browser->followRedirect();
            self::assertSame(1, $result->filter('.alert-danger[role=status]')->count(), $name.': refused');
            self::assertMatchesRegularExpression('/widersprüchliche Einstellungen|nicht freigegeben/', $result->filter('.alert[role=status]')->text(), $name.': the reason, no bypass');
        }
        $remaining = $this->businessConnection()->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'async'");
        self::assertTrue(is_numeric($remaining) && 1 === (int) $remaining, 'nothing removed');
        self::assertSame(0, $pages['async']->filter('button[value=retry]')->count(), 'retry only on failure transports');
    }
}
