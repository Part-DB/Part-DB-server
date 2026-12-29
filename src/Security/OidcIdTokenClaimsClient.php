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


namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcIdToken;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Adds the claims of the ID token to the ones from the userinfo endpoint, as some providers put certain claims only in
 * one of them (e.g. Microsoft Entra ID returns the username and groups only in the ID token).
 * If a claim exists in both, the value from the userinfo endpoint is used.
 *
 * @see \App\Tests\Security\OidcLoginTest
 */
#[AsDecorator('security.authenticator.oidc_login.client.main')]
final class OidcIdTokenClaimsClient implements OidcClientInterface
{
    /** @var array{string, string}|null The access token and the ID token issued together with it */
    private ?array $tokens = null;

    public function __construct(
        private readonly OidcClientInterface $inner,
        #[Autowire(service: 'security.authenticator.oidc_login.id_token.main')]
        private readonly OidcIdToken $idToken,
    ) {
    }

    public function exchangeCode(string $code, string $redirectUri, ?string $codeVerifier = null): array
    {
        $this->tokens = null;
        $data = $this->inner->exchangeCode($code, $redirectUri, $codeVerifier);

        if (is_string($data['access_token'] ?? null) && is_string($data['id_token'] ?? null)) {
            $this->tokens = [$data['access_token'], $data['id_token']];
        }

        return $data;
    }

    public function fetchUserInfo(string $accessToken): array
    {
        [$expectedAccessToken, $idToken] = $this->tokens ?? [null, null];
        $this->tokens = null;

        $claims = $this->inner->fetchUserInfo($accessToken);
        if ($idToken === null || $expectedAccessToken !== $accessToken) {
            return $claims;
        }

        //The authenticator has already verified the signature and claims of the ID token, before it calls this method
        $idTokenClaims = $this->idToken->decode($idToken);
        //The authenticator compares the subject of both sources, so a missing one must not be filled up here
        unset($idTokenClaims['sub']);

        return $claims + $idTokenClaims;
    }

    public function request(string $endpoint, array $body = [], array $options = []): ResponseInterface
    {
        return $this->inner->request($endpoint, $body, $options);
    }

    public function refreshToken(#[\SensitiveParameter] string $refreshToken, array $scopes = []): array
    {
        return $this->inner->refreshToken($refreshToken, $scopes);
    }

    public function getClientAuthenticationMethod(): string
    {
        return $this->inner->getClientAuthenticationMethod();
    }
}
