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


namespace App\Tests\Security;

use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * The logins used in tests (loginUser() and HTTP basic) do not record when the user authenticated. Treat them as recent
 * logins, so that the tests can access sensitive pages. To test an old login, pass the time of it to loginUser():
 * $client->loginUser($user, 'main', ['auth_proofs' => ['pwd' => time() - 86400]])
 */
final readonly class RecentLoginTrustResolver implements AuthenticationTrustResolverInterface
{
    public function __construct(private AuthenticationTrustResolverInterface $inner)
    {
    }

    public function isAuthenticated(?TokenInterface $token = null): bool
    {
        return $this->inner->isAuthenticated($token);
    }

    public function isRememberMe(?TokenInterface $token = null): bool
    {
        return $this->inner->isRememberMe($token);
    }

    public function isFullFledged(?TokenInterface $token = null): bool
    {
        return $this->inner->isFullFledged($token);
    }

    public function isAuthenticatedRecently(?TokenInterface $token = null): bool
    {
        return $this->hasNoProofs($token) || $this->inner->isAuthenticatedRecently($token);
    }

    public function isAuthenticatedVeryRecently(?TokenInterface $token = null): bool
    {
        return $this->hasNoProofs($token) || $this->inner->isAuthenticatedVeryRecently($token);
    }

    private function hasNoProofs(?TokenInterface $token): bool
    {
        return $token !== null && $this->isFullFledged($token) && $token->getAuthenticationProofs() === [];
    }
}
