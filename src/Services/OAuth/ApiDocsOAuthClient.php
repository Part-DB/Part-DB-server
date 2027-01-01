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


namespace App\Services\OAuth;

use App\Entity\UserSystem\ApiTokenLevel;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides the built-in OAuth client, which is used by the interactive documentation of the API to get an access token for the
 * user, so that the endpoints can be tried out without creating an API token.
 *
 * It is created when it is needed for the first time. Administrators can deactivate it like all other clients.
 * @see \App\Tests\Services\OAuth\ApiDocsOAuthClientTest
 */
final readonly class ApiDocsOAuthClient
{
    public const IDENTIFIER = 'partdb-api-docs';

    /** The page of Swagger UI, which passes the authorization code to the documentation, relative to the base URL of Part-DB */
    public const REDIRECT_PATH = 'bundles/apiplatform/swagger-ui/oauth2-redirect.html';

    public function __construct(
        private ClientManagerInterface $clientManager,
        private OAuthRedirectUriValidator $redirectUriValidator,
        private Security $security,
        #[Autowire('%partdb.oauth_server.enabled%')]
        private bool $oauthServerEnabled,
        #[Autowire('%partdb.default_uri%')]
        private string $defaultUri,
    ) {
    }

    /**
     * Returns the identifier of the client, or null if the current user can not log in with it.
     *
     * @param string $redirectUri The redirect URI used by the documentation. It depends on the Host header of the request, so it is
     *                            never stored, but only compared with the one based on the configured DEFAULT_URI.
     */
    public function getIdentifier(string $redirectUri): ?string
    {
        $trustedRedirectUri = $this->defaultUri.self::REDIRECT_PATH;

        if (!$this->oauthServerEnabled || $redirectUri !== $trustedRedirectUri
            || !$this->redirectUriValidator->isAllowed($trustedRedirectUri)
            //Required by the consent screen
            || !$this->security->isGranted('@api.manage_tokens')) {
            return null;
        }

        $client = $this->clientManager->find(self::IDENTIFIER);
        if ($client === null) {
            $client = new Client('Part-DB API documentation', self::IDENTIFIER, null);
            $client->setRedirectUris(new RedirectUri($trustedRedirectUri));
            $client->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
            $client->setScopes(...array_map(static fn(string $scope): Scope => new Scope($scope), ApiTokenLevel::advertisedScopes()));
            $client->setActive(true);

            try {
                $this->clientManager->save($client);
            } catch (UniqueConstraintViolationException) {
                //Another request has created it in the meantime
            }

            return self::IDENTIFIER;
        }

        if (!$client->isActive()) {
            return null;
        }

        //The DEFAULT_URI was changed
        if (array_map(strval(...), $client->getRedirectUris()) !== [$trustedRedirectUri]) {
            $client->setRedirectUris(new RedirectUri($trustedRedirectUri));
            $this->clientManager->save($client);
        }

        return self::IDENTIFIER;
    }

    /**
     * Returns the address, under which the documentation has to be opened to be able to log in, or null if the address is not the
     * reason why the login is not available (or if the user could not use it anyway).
     *
     * @param string $redirectUri The redirect URI used by the documentation
     */
    public function getRequiredBaseUri(string $redirectUri): ?string
    {
        if (!$this->oauthServerEnabled || $redirectUri === $this->defaultUri.self::REDIRECT_PATH
            || !$this->security->isGranted('@api.manage_tokens')) {
            return null;
        }

        //An administrator has deactivated the client, so another address would not help
        if ($this->clientManager->find(self::IDENTIFIER)?->isActive() === false) {
            return null;
        }

        return $this->defaultUri;
    }

    /**
     * Returns true if the login is not available, because the configured DEFAULT_URI does not use HTTPS.
     */
    public function isDefaultUriInsecure(): bool
    {
        return $this->oauthServerEnabled && !$this->redirectUriValidator->isAllowed($this->defaultUri.self::REDIRECT_PATH)
            && $this->security->isGranted('@api.manage_tokens');
    }
}
