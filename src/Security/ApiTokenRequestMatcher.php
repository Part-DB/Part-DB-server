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

namespace App\Security;

use App\Security\OAuth\OAuthBearerAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Matches all requests, which are authenticated with an API token or an OAuth2 access token. These requests are handled
 * by the stateless "api_token" firewall, so that they neither start a session nor change an existing one.
 *
 * Requests with an Authorization header, which none of our authenticators is responsible for (e.g. added by a reverse
 * proxy), must not match, as they still have to use the normal browser login of the "main" firewall.
 *
 * All requests to routes declared as stateless (the endpoints of the REST API) match too, even without a token. So the
 * login in the browser is ignored there, and other websites can not use it to access the API.
 */
final readonly class ApiTokenRequestMatcher implements RequestMatcherInterface
{
    public function __construct(
        private ApiTokenAuthenticator $apiTokenAuthenticator,
        private OAuthBearerAuthenticator $oauthBearerAuthenticator,
    ) {
    }

    public function matches(Request $request): bool
    {
        return $request->attributes->get('_stateless') === true
            || $this->apiTokenAuthenticator->supports($request) === true
            || $this->oauthBearerAuthenticator->supports($request);
    }
}
