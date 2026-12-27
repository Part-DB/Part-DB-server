<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\Security;

use App\DataFixtures\APITokenFixtures;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\User;
use App\Security\ApiTokenRequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Requests with an API token are handled by their own stateless firewall, and must not use the session.
 */
final class ApiTokenStatelessFirewallTest extends WebTestCase
{
    private function requestWithToken(KernelBrowser $client, string $url, string $token, string $prefix = 'Bearer'): void
    {
        $client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => $prefix.' '.$token, 'HTTP_ACCEPT' => 'application/ld+json, application/json']);
    }

    private function createLoggedInClient(): KernelBrowser
    {
        $client = self::createClient();
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'admin']);

        return $client->loginUser($user);
    }

    public static function urlProvider(): \Iterator
    {
        yield 'REST API' => ['/api/parts', 'Bearer', 200];
        yield 'KiCad API' => ['/kicad-api/v1/categories.json', 'Token', 200];
        yield 'API entrypoint' => ['/api', 'Bearer', 200];
        yield 'not existing' => ['/api/parts/999999', 'Bearer', 404];
        yield 'forbidden' => ['/api/users', 'Bearer', 403];
        yield 'web page' => ['/en/parts', 'Bearer', 403];
    }

    #[DataProvider('urlProvider')]
    public function testTokenRequestsDoNotStartASession(string $url, string $prefix, int $expectedStatus): void
    {
        $client = self::createClient();
        $this->requestWithToken($client, $url, APITokenFixtures::TOKEN_READONLY, $prefix);

        self::assertResponseStatusCodeSame($expectedStatus);
        self::assertFalse($client->getRequest()->getSession()->isStarted());
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testWrongTokenDoesNotStartASession(): void
    {
        $client = self::createClient();
        $this->requestWithToken($client, '/api/parts', 'tcp_wrong');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testUsersWhichMustChangeTheirPasswordAreStillRedirected(): void
    {
        $client = self::createClient();
        $doctrine = self::getContainer()->get('doctrine');
        $token = $doctrine->getRepository(ApiToken::class)->findOneBy(['token' => APITokenFixtures::TOKEN_READONLY]);
        $token->getUser()->setNeedPwChange(true);
        $doctrine->getManager()->flush();

        $this->requestWithToken($client, '/api/parts', APITokenFixtures::TOKEN_READONLY);

        self::assertResponseStatusCodeSame(302);
        self::assertFalse($client->getRequest()->getSession()->isStarted());
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testTokenRequestsDoNotChangeTheBrowserLogin(): void
    {
        $client = $this->createLoggedInClient();

        //The token has to be used, even if there is a session with more permissions
        $this->requestWithToken($client, '/api/users', APITokenFixtures::TOKEN_READONLY);
        self::assertResponseStatusCodeSame(403);
        $this->requestWithToken($client, '/api/parts', 'tcp_wrong');
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/api/users', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    /**
     * Reverse proxies might add their own Authorization header, which must not prevent the login in the browser.
     */
    #[DataProvider('foreignHeaderProvider')]
    public function testForeignAuthorizationHeadersUseTheBrowserLogin(string $header): void
    {
        //If the OAuth2 server is enabled (like in the test environment), all other bearer tokens are treated as OAuth2 tokens
        $previous = [$_SERVER['OAUTH_SERVER_ENABLED'] ?? null, $_ENV['OAUTH_SERVER_ENABLED'] ?? null];
        $_SERVER['OAUTH_SERVER_ENABLED'] = $_ENV['OAUTH_SERVER_ENABLED'] = '0';

        try {
            $client = $this->createLoggedInClient();
            $request = Request::create('/en/parts', server: ['HTTP_AUTHORIZATION' => $header]);
            self::assertFalse(self::getContainer()->get(ApiTokenRequestMatcher::class)->matches($request));

            $client->request('GET', '/en/parts', server: ['HTTP_AUTHORIZATION' => $header]);
            self::assertResponseIsSuccessful();
        } finally {
            [$_SERVER['OAUTH_SERVER_ENABLED'], $_ENV['OAUTH_SERVER_ENABLED']] = $previous;
        }
    }

    public static function foreignHeaderProvider(): \Iterator
    {
        yield 'token of a proxy' => ['Bearer eyJhbGciOiJub25lIn0.e30.'];
        yield 'other scheme' => ['Negotiate abcdef'];
    }
}
