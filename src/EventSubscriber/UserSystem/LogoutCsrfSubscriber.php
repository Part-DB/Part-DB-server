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

namespace App\EventSubscriber\UserSystem;

use Nbgrp\OneloginSamlBundle\Security\Http\Authenticator\Token\SamlToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Requires a valid CSRF token to log out, so that other sites can not log out our users.
 *
 * The enable_csrf option of the firewall can not be used for this, as the logout URL is also the SAML single logout
 * endpoint: the identity provider redirects the user to it with a SAML message, but without a CSRF token.
 */
final readonly class LogoutCsrfSubscriber implements EventSubscriberInterface
{
    public function __construct(private CsrfTokenManagerInterface $csrfTokenManager)
    {
    }

    public static function getSubscribedEvents(): array
    {
        //Must run before all other listeners, as they already log out the user (locally or at the identity provider)
        return [LogoutEvent::class => ['checkCsrfToken', 1024]];
    }

    public function checkCsrfToken(LogoutEvent $event): void
    {
        $token = $event->getToken();
        $request = $event->getRequest();

        //Without a logged-in user there is nothing to protect
        if ($token === null || ($token instanceof SamlToken && $this->isSamlLogoutMessage($request))) {
            return;
        }

        $csrf_token = new CsrfToken('logout', $request->request->getString('_csrf_token'));
        if (!$request->isMethod('POST') || !$this->csrfTokenManager->isTokenValid($csrf_token)) {
            throw new LogoutException('Invalid CSRF token.');
        }
    }

    private function isSamlLogoutMessage(Request $request): bool
    {
        return $request->isMethod('GET') && ($request->query->has('SAMLResponse') || $request->query->has('SAMLRequest'));
    }
}
