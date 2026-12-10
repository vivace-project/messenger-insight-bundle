<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * The backend of the test application through the native kernel browser (real routing, firewall,
 * Vivace admin, theme, Twig and session); one in-memory user per role set (tests/TestApplication/config/backend.php).
 */
trait BackendClient
{
    private ?KernelBrowser $browser = null;

    /**
     * @param array<string, mixed> $insight
     * @param array<string, mixed> $options
     */
    private function backend(array $insight = [], array $options = []): KernelBrowser
    {
        $kernel = $this->bootApp(['backend' => true] + ([] === $insight ? [] : ['insight' => $insight]) + $options);
        $client = $kernel->getContainer()->get('test.client');
        \assert($client instanceof KernelBrowser);
        $client->disableReboot(); // one kernel per test: the SQLite state and the session stay
        if ('1' === getenv('MI_TEST_WEB_THROW')) {
            $client->catchExceptions(false); // diagnosis: the exception instead of the error page
        }

        return $this->browser = $client;
    }

    private function login(string $user): void
    {
        \assert(null !== $this->browser);
        $provider = $this->service('security.user.provider.concrete.users');
        \assert($provider instanceof UserProviderInterface);
        $this->browser->loginUser($provider->loadUserByIdentifier($user), 'main');
    }

    private function get(string $url): Crawler
    {
        \assert(null !== $this->browser);

        return $this->browser->request('GET', $url);
    }

    private function httpStatus(): int
    {
        \assert(null !== $this->browser);

        return $this->browser->getResponse()->getStatusCode();
    }

    private function body(): string
    {
        \assert(null !== $this->browser);

        return (string) $this->browser->getResponse()->getContent();
    }
}
