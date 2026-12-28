<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

use App\Entity\UserSystem\User;
use App\EventSubscriber\UserSystem\LogoutCsrfSubscriber;
use Nbgrp\OneloginSamlBundle\Security\Http\Authenticator\Token\SamlToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class LogoutCsrfSubscriberTest extends TestCase
{
    public static function logoutProvider(): \Iterator
    {
        $user = new UsernamePasswordToken(new User(), 'main');
        $saml = new SamlToken(new User(), 'main', [], []);
        $get = static fn (array $query = []): Request => Request::create('/logout', 'GET', $query);
        $post = static fn (string $token): Request => Request::create('/logout', 'POST', ['_csrf_token' => $token]);

        yield 'valid token' => [$user, $post('valid'), true];
        yield 'invalid token' => [$user, $post('wrong'), false];
        yield 'no token' => [$user, $get(), false];
        yield 'token in URL' => [$user, $get(['_csrf_token' => 'valid']), false];
        yield 'not logged in' => [null, $get(), true];
        yield 'SAML user, valid token' => [$saml, $post('valid'), true];
        yield 'SAML user, no token' => [$saml, $get(), false];
        yield 'SAML user, back from the identity provider' => [$saml, $get(['SAMLResponse' => 'x']), true];
        yield 'SAML user, logout started by the identity provider' => [$saml, $get(['SAMLRequest' => 'x']), true];
        yield 'SAML message for a local user' => [$user, $get(['SAMLRequest' => 'x']), false];
    }

    #[DataProvider('logoutProvider')]
    public function testCheckCsrfToken(?TokenInterface $token, Request $request, bool $allowed): void
    {
        $manager = $this->createStub(CsrfTokenManagerInterface::class);
        $manager->method('isTokenValid')->willReturnCallback(
            static fn (CsrfToken $token): bool => $token->getId() === 'logout' && $token->getValue() === 'valid'
        );

        if ($allowed) {
            $this->expectNotToPerformAssertions();
        } else {
            $this->expectException(LogoutException::class);
        }
        (new LogoutCsrfSubscriber($manager))->checkCsrfToken(new LogoutEvent($request, $token));
    }
}
