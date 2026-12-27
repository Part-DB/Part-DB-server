<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Security;

use App\Services\UserSystem\PasswordlessWebauthnManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Logs in a user with a webauthn key only, without a username and password.
 * @see \App\Tests\Controller\WebauthnPasswordlessTest
 */
final class WebauthnLoginAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    public const LOGIN_ROUTE = 'webauthn_login';

    public function __construct(
        private readonly PasswordlessWebauthnManager $webauthnManager,
        private readonly LoggerInterface $logger,
        //Use the handlers of the password login, so that the user is redirected in the same way
        #[Autowire(service: 'security.authentication.success_handler.main.form_login')]
        private readonly AuthenticationSuccessHandlerInterface $successHandler,
        #[Autowire(service: 'security.authentication.failure_handler.main.form_login')]
        private readonly AuthenticationFailureHandlerInterface $failureHandler,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && $request->attributes->get('_route') === self::LOGIN_ROUTE;
    }

    public function authenticate(Request $request): Passport
    {
        if (!$this->webauthnManager->isAllowed()) {
            throw new CustomUserMessageAuthenticationException('webauthn_login.error.not_allowed');
        }

        try {
            $key = $this->webauthnManager->finishAuthentication($request, $request->request->getString('_auth_code'));
        } catch (\RuntimeException $exception) {
            $this->logger->info('Passwordless login failed: '.$exception->getMessage(), ['exception' => $exception]);
            throw new CustomUserMessageAuthenticationException('webauthn_login.error.failed', [], 0, $exception);
        }

        //Keys which were only registered as second factor must not replace the password
        if (!$key->isPasswordlessLogin()) {
            throw new CustomUserMessageAuthenticationException('webauthn_login.error.not_enabled');
        }

        $user = $key->getUser() ?? throw new \LogicException('The key does not belong to a user.');

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return new WebauthnLoginToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles());
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return $this->successHandler->onAuthenticationSuccess($request, $token);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->failureHandler->onAuthenticationFailure($request, $exception);
    }

    public function isInteractive(): bool
    {
        return true;
    }
}
