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

    public static function requiredActionProvider(): \Iterator
    {
        yield 'password change' => [true, false, '/api/parts', APITokenFixtures::TOKEN_READONLY];
        yield '2FA' => [false, true, '/api/parts', APITokenFixtures::TOKEN_READONLY];
        yield 'both' => [true, true, '/kicad-api/v1/', APITokenFixtures::TOKEN_READONLY];
        yield 'web page' => [true, false, '/en/parts', APITokenFixtures::TOKEN_FULL];
    }

    /**
     * The settings page can not be opened with a token, so API clients must get an error instead of a redirect to it.
     */
    #[DataProvider('requiredActionProvider')]
    public function testRequiredUserActionIsReportedAsError(bool $passwordChange, bool $tfa, string $url, string $tokenSecret): void
    {
        $client = self::createClient();
        $doctrine = self::getContainer()->get('doctrine');
        $token = $doctrine->getRepository(ApiToken::class)->findByPlainToken($tokenSecret);
        $token->getUser()->setNeedPwChange($passwordChange);
        $token->getUser()->getGroup()->setEnforce2FA($tfa);
        $doctrine->getManager()->flush();

        $this->requestWithToken($client, $url, $tokenSecret);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $error = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(403, $error['status']);
        self::assertSame($passwordChange, str_contains($error['detail'], 'password'));
        self::assertSame($tfa, str_contains($error['detail'], 'two-factor'));
        self::assertFalse($client->getRequest()->getSession()->isStarted());
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testBrowserLoginIsStillRedirectedToTheSettings(): void
    {
        $client = $this->createLoggedInClient();
        $doctrine = self::getContainer()->get('doctrine');
        $doctrine->getRepository(User::class)->findOneBy(['name' => 'admin'])->setNeedPwChange(true);
        $doctrine->getManager()->flush();

        $client->request('GET', '/en/parts');
        self::assertResponseRedirects();
        self::assertStringContainsString('/user/settings', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTokenRequestsDoNotChangeTheBrowserLogin(): void
    {
        $client = $this->createLoggedInClient();

        //The token has to be used, even if there is a session with more permissions
        $this->requestWithToken($client, '/api/users', APITokenFixtures::TOKEN_READONLY);
        self::assertResponseStatusCodeSame(403);
        $this->requestWithToken($client, '/api/parts', 'tcp_wrong');
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/en/parts');
        self::assertResponseIsSuccessful();
    }

    /**
     * Otherwise other websites could access the API with the login of the browser.
     */
    #[DataProvider('loginProvider')]
    public function testEndpointsRequireAToken(bool $loggedIn, string $method, string $url, string $accept): void
    {
        $client = $loggedIn ? $this->createLoggedInClient() : self::createClient();
        if ($loggedIn) {
            //loginUser() also authenticates the first request without the session, so only the following ones use the cookie
            $client->request('GET', '/en/user/settings');
            self::assertResponseIsSuccessful();
        }
        $client->request($method, $url, server: ['HTTP_ACCEPT' => $accept, 'CONTENT_TYPE' => 'application/json'], content: '{"name": "test"}');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([], $client->getResponse()->headers->getCookies());
    }

    public static function loginProvider(): \Iterator
    {
        foreach (['logged in' => true, 'not logged in' => false] as $name => $loggedIn) {
            yield $name.', JSON' => [$loggedIn, 'GET', '/api/parts', 'application/json'];
            yield $name.', opened in browser' => [$loggedIn, 'GET', '/api/parts', 'text/html,application/xhtml+xml,*/*;q=0.8'];
            yield $name.', by suffix' => [$loggedIn, 'GET', '/api/parts/1.json', 'text/html,application/xhtml+xml,*/*;q=0.8'];
            yield $name.', write' => [$loggedIn, 'POST', '/api/categories', 'application/json'];
        }
    }

    #[DataProvider('documentationProvider')]
    public function testDocumentationIsAvailableWithTheBrowserLogin(string $url, string $accept): void
    {
        $client = $this->createLoggedInClient();
        $client->request('GET', '/en/user/settings');
        $client->request('GET', $url, server: ['HTTP_ACCEPT' => $accept]);
        self::assertResponseIsSuccessful();
    }

    public static function documentationProvider(): \Iterator
    {
        yield 'interactive' => ['/api', 'text/html'];
        yield 'interactive docs' => ['/api/docs', 'text/html'];
        yield 'OpenAPI' => ['/api/docs.json', '*/*'];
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
