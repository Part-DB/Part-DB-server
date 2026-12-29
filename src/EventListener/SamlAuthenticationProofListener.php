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


namespace App\EventListener;

use Nbgrp\OneloginSamlBundle\Security\Http\Authenticator\Passport\Badge\SamlAttributesBadge;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Records the time of SAML logins, so that they count as recent login.
 * Symfony only does this for interactive authenticators, which the one of the SAML bundle is not marked as.
 */
#[AsEventListener]
final readonly class SamlAuthenticationProofListener
{
    public function __invoke(LoginSuccessEvent $event): void
    {
        if (!$event->getPassport()->hasBadge(SamlAttributesBadge::class)) {
            return;
        }

        $token = $event->getAuthenticatedToken();
        $token->setAuthenticationProofs([AuthenticationMethod::UNSPECIFIED => time()] + $token->getAuthenticationProofs());
    }
}
