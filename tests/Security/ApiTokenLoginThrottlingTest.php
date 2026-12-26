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
use App\Security\TokenAwareLoginRateLimiter;
use League\Bundle\OAuth2ServerBundle\Security\Passport\Badge\ScopeBadge;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final class ApiTokenLoginThrottlingTest extends WebTestCase
{
    private const IP = '192.0.2.77';

    private function requestWithToken(KernelBrowser $client, string $token): int
    {
        $client->request('GET', '/api/tokens/current', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => self::IP]);

        return $client->getResponse()->getStatusCode();
    }

    public function testValidTokenWorksAfterManyFailedLogins(): void
    {
        $client = self::createClient();
        //The limits are normally stored in a cache, which is shared with (and cleared by) other tests
        $client->disableReboot();
        foreach (['global', 'local'] as $name) {
            self::getContainer()->set('limiter.storage._login_'.$name.'_main', new InMemoryStorage());
        }

        //The limit per IP address is 25 failed logins per minute
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(401, $this->requestWithToken($client, 'tcp_wrong'));
        }

        //Wrong tokens are still counted, so other logins from this IP address are blocked
        $limiter = self::getContainer()->get('security.login_throttling.main.limiter');
        self::assertInstanceOf(TokenAwareLoginRateLimiter::class, $limiter);
        self::assertSame(0, $limiter->peek(Request::create('/', server: ['REMOTE_ADDR' => self::IP]))->getRemainingTokens());

        self::assertSame(200, $this->requestWithToken($client, APITokenFixtures::TOKEN_ADMIN));
        //The successful request must not give back attempts
        self::assertSame(0, $limiter->peek(Request::create('/', server: ['REMOTE_ADDR' => self::IP]))->getRemainingTokens());
    }

    public static function passportProvider(): \Iterator
    {
        yield 'OAuth token' => [[new ScopeBadge([])], 0];
        yield 'other login' => [[], 1];
    }

    #[DataProvider('passportProvider')]
    public function testOnlyTokensAreExempt(array $badges, int $expectedCalls): void
    {
        $request = Request::create('/');
        $stack = new RequestStack();
        $stack->push($request);

        $inner = $this->createMock(PeekableRequestRateLimiterInterface::class);
        $inner->expects($this->exactly($expectedCalls))->method('consume')->willReturn((new NoLimiter())->consume());
        $inner->expects($this->exactly($expectedCalls))->method('reset');

        $limiter = new TokenAwareLoginRateLimiter($inner, $stack);
        $limiter->checkPassport(new CheckPassportEvent(self::createStub(AuthenticatorInterface::class), new SelfValidatingPassport(new UserBadge('admin'), $badges)));
        self::assertTrue($limiter->consume($request)->isAccepted());
        $limiter->reset($request);
    }
}
