<?php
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

declare(strict_types=1);

namespace App\EventSubscriber\LogSystem;

use App\Entity\LogSystem\LoginFailedLogEntry;
use App\Entity\LogSystem\LoginFailureReason;
use App\Entity\UserSystem\User;
use App\Security\ApiTokenAuthenticator;
use App\Security\OAuth\OAuthBearerAuthenticator;
use App\Security\WebauthnLoginAuthenticator;
use App\Services\LogSystem\EventLogger;
use Nbgrp\OneloginSamlBundle\Security\Http\Authenticator\SamlAuthenticator;
use Scheb\TwoFactorBundle\Security\Http\Authenticator\TwoFactorAuthenticator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\OidcLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Logs failed logins, so that attacks can be noticed. As everybody can cause them, only a limited number is logged.
 * @see \App\Tests\EventSubscriber\LogLoginFailureSubscriberTest
 */
final readonly class LogLoginFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EventLogger $eventLogger,
        #[Autowire('%partdb.gdpr_compliance%')]
        private bool $gdpr_compliance,
        #[Autowire(service: 'limiter.failed_login_log')]
        private RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.failed_login_log_global')]
        private RateLimiterFactoryInterface $globalLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginFailureEvent::class => 'onLoginFailure'];
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $reason = $this->getReason($event);
        if ($reason === null) {
            return;
        }

        $ip = $event->getRequest()->getClientIp() ?? 'unknown';
        $limit = $this->ipLimiter->create($ip)->consume();
        if (!$limit->isAccepted()) {
            return;
        }
        $global_limit = $this->globalLimiter->create()->consume();
        if (!$global_limit->isAccepted()) {
            return;
        }

        $log = new LoginFailedLogEntry($ip, $reason, $this->gdpr_compliance && $ip !== 'unknown');
        $user = $this->getUser($event);
        if ($user !== null) {
            $log->setTargetElement($user);
        }
        if ($limit->getRemainingTokens() === 0 || $global_limit->getRemainingTokens() === 0) {
            $log->setLimitReached();
        }

        $this->eventLogger->logAndFlush($log);
    }

    /**
     * Returns why the login failed, or null if it should not be logged.
     */
    private function getReason(LoginFailureEvent $event): ?LoginFailureReason
    {
        $exception = $event->getException();
        $authenticator = $event->getAuthenticator();

        //These happen all the time without any login attempt: OAuth clients only renew their tokens after they expired,
        //and a remember me cookie or a login form can be outdated
        if ($authenticator instanceof OAuthBearerAuthenticator || $authenticator instanceof RememberMeAuthenticator
            || $exception instanceof InvalidCsrfTokenException) {
            return null;
        }
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return LoginFailureReason::THROTTLED;
        }
        if ($exception instanceof AccountStatusException || $exception->getPrevious() instanceof AccountStatusException) {
            return LoginFailureReason::ACCOUNT;
        }

        return match (true) {
            //Clients can use an expired token for a long time, but only unknown ones are suspicious
            $authenticator instanceof ApiTokenAuthenticator => $exception instanceof BadCredentialsException ? LoginFailureReason::API_TOKEN : null,
            $authenticator instanceof TwoFactorAuthenticator => LoginFailureReason::TWO_FACTOR,
            $authenticator instanceof WebauthnLoginAuthenticator => LoginFailureReason::SECURITY_KEY,
            $authenticator instanceof SamlAuthenticator, $authenticator instanceof OidcLoginAuthenticator => LoginFailureReason::SSO,
            default => LoginFailureReason::PASSWORD,
        };
    }

    private function getUser(LoginFailureEvent $event): ?User
    {
        try {
            $user = $event->getPassport()?->getUser();
        } catch (AuthenticationException) { //There is no user with the entered name
            return null;
        }

        return $user instanceof User && $user->getID() !== null ? $user : null;
    }
}
