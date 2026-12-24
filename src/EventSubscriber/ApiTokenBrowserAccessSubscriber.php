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

namespace App\EventSubscriber;

use App\Security\ApiTokenAuthenticatedToken;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Forbids API tokens (personal access tokens and OAuth2 access tokens) the access to everything that is not meant for
 * API clients (basically all pages meant for the browser), unless the token has the full access level.
 */
final readonly class ApiTokenBrowserAccessSubscriber implements EventSubscriberInterface
{
    private const REQUIRED_ROLE = 'ROLE_API_FULL';

    /**
     * Everything that is not listed here is considered to be a browser page.
     * The routes of the KiCad API also exist with a locale prefix as deprecated alias.
     */
    private const API_PATHS_REGEX = '#^/(?:api|(?:[a-z]{2}(?:_[A-Z]{2})?/)?kicad-api|mcp|media/cache|oauth/(?:token|device-code|register))(?:/|$)#D';

    /** The API returns links to these routes, so that clients can retrieve the attachment files. */
    private const ALLOWED_ROUTES = ['attachment_view', 'attachment_download'];

    public function __construct(private TokenStorageInterface $tokenStorage)
    {
    }

    public static function getSubscribedEvents(): array
    {
        //Must run directly after the firewall (priority 8), which authenticates the user
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 7],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (preg_match(self::API_PATHS_REGEX, $request->getPathInfo()) === 1
            || in_array($request->attributes->get('_route'), self::ALLOWED_ROUTES, true)) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        //Impersonation wraps the original token, so we have to check how the impersonator logged in
        while ($token instanceof SwitchUserToken) {
            $token = $token->getOriginalToken();
        }

        if (!$token instanceof ApiTokenAuthenticatedToken && !$token instanceof OAuth2Token) {
            return;
        }

        if (!in_array(self::REQUIRED_ROLE, $token->getRoleNames(), true)) {
            throw new AccessDeniedException('API tokens can only access browser pages, if they have the "Full" access level.');
        }
    }
}
