<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\DataFixtures\APITokenFixtures;
use App\Entity\UserSystem\User;
use App\EventSubscriber\ApiTokenBrowserAccessSubscriber;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ApiTokenBrowserAccessSubscriberTest extends WebTestCase
{
    public static function restrictedTokenProvider(): \Generator
    {
        foreach ([APITokenFixtures::TOKEN_READONLY, APITokenFixtures::TOKEN_EDIT, APITokenFixtures::TOKEN_ADMIN] as $token) {
            foreach (['/en/', '/en/parts', '/en/part/1/info', '/en/category/new', '/en/tree/tools'] as $url) {
                yield $token.' '.$url => [$token, $url];
            }
        }
    }

    #[DataProvider('restrictedTokenProvider')]
    public function testRestrictedTokensCanNotAccessBrowserPages(string $token, string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testFullTokenCanAccessBrowserPages(): void
    {
        $client = self::createClient();
        $client->request('GET', '/en/parts', server: ['HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_FULL]);

        self::assertResponseIsSuccessful();
    }

    #[DataProvider('apiUrlProvider')]
    public function testRestrictedTokensCanAccessApi(string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_READONLY]);

        self::assertResponseIsSuccessful();
    }

    public static function apiUrlProvider(): \Generator
    {
        yield ['/api/parts'];
        yield ['/kicad-api/v1/'];
        yield ['/en/kicad-api/v1/'];
        yield ['/en/kicad-api/v1/categories.json'];
    }

    public function testTokenIsNotRestoredFromSessionCookie(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/users', server: ['HTTP_AUTHORIZATION' => 'Bearer '.APITokenFixtures::TOKEN_ADMIN]);
        self::assertResponseIsSuccessful();

        //The client keeps the session cookie, but does not send the token anymore. The token must not be restored from
        //the session, so this request is not authenticated anymore.
        $client->request('GET', '/api/users');
        self::assertResponseStatusCodeSame(401);
    }

    public function testBrowserLoginIsNotRestricted(): void
    {
        $client = self::createClient();
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);
        $client->request('GET', '/en/parts');

        self::assertResponseIsSuccessful();
    }

    #[DataProvider('attachmentRouteProvider')]
    public function testAttachmentFilesAreAccessible(string $route, bool $allowed): void
    {
        self::assertSame($allowed, $this->isAllowed($this->oauthToken('read_only'), '/en/attachment/1/x', $route));
    }

    public static function attachmentRouteProvider(): \Generator
    {
        yield ['attachment_view', true];
        yield ['attachment_download', true];
        yield ['attachment_list', false];
        yield ['attachment_html_sandbox', false];
    }

    public function testOAuthTokens(): void
    {
        self::assertFalse($this->isAllowed($this->oauthToken('admin'), '/en/parts'));
        self::assertTrue($this->isAllowed($this->oauthToken('admin'), '/api/parts'));
        self::assertTrue($this->isAllowed($this->oauthToken('admin'), '/mcp'));
        self::assertTrue($this->isAllowed($this->oauthToken('full'), '/en/parts'));

        //Only whole path segments count
        self::assertFalse($this->isAllowed($this->oauthToken('admin'), '/apifoo'));
    }

    public function testImpersonationUsesOriginalToken(): void
    {
        $user = new User();
        $user->setName('other');

        self::assertFalse($this->isAllowed(new SwitchUserToken($user, 'main', [], $this->oauthToken('admin')), '/en/parts'));
        self::assertTrue($this->isAllowed(new SwitchUserToken($user, 'main', [], $this->oauthToken('full')), '/en/parts'));
    }

    private function oauthToken(string $scope): OAuth2Token
    {
        $user = new User();
        $user->setName('test');

        return new OAuth2Token($user, 'token-id', 'client-id', [$scope], 'ROLE_API_');
    }

    private function isAllowed(TokenInterface $token, string $path, ?string $route = null): bool
    {
        $storage = new TokenStorage();
        $storage->setToken($token);

        $request = Request::create($path);
        $request->attributes->set('_route', $route);
        $event = new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            (new ApiTokenBrowserAccessSubscriber($storage))->onKernelRequest($event);
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }
}
