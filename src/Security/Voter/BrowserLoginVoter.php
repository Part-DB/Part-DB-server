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


namespace App\Security\Voter;

use App\Security\ApiTokenAuthenticatedToken;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Like IS_AUTHENTICATED_FULLY, but additionally requires that the user logged in interactively (in the browser).
 * IS_AUTHENTICATED_FULLY is also fulfilled by requests authenticated with an API or OAuth token, so it must not be
 * used to protect things like account security settings.
 *
 * IS_AUTHENTICATED_RECENTLY_IN_BROWSER additionally requires that the user has proven their identity recently ("sudo mode").
 * Otherwise, they are asked to do it again, see App\Security\ReAuthenticationEntryPoint.
 * IS_AUTHENTICATED_VERY_RECENTLY_IN_BROWSER is the same with a shorter period, for single actions with a high impact. Do not
 * use it for forms, which take a while to fill out, as the input is lost if the period ends in the meantime.
 * The periods are configured by (very_)recent_authentication_lifetime in config/packages/security.yaml.
 *
 * @extends Voter<string, mixed>
 * @see \App\Tests\Security\Voter\BrowserLoginVoterTest
 */
final class BrowserLoginVoter extends Voter
{
    public const ATTRIBUTE = 'IS_AUTHENTICATED_FULLY_IN_BROWSER';
    public const ATTRIBUTE_RECENTLY = 'IS_AUTHENTICATED_RECENTLY_IN_BROWSER';
    public const ATTRIBUTE_VERY_RECENTLY = 'IS_AUTHENTICATED_VERY_RECENTLY_IN_BROWSER';

    public function __construct(
        #[Autowire(service: 'security.authentication.trust_resolver')]
        private readonly AuthenticationTrustResolverInterface $trustResolver)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::ATTRIBUTE, self::ATTRIBUTE_RECENTLY, self::ATTRIBUTE_VERY_RECENTLY], true);
    }

    public function supportsAttribute(string $attribute): bool
    {
        return in_array($attribute, [self::ATTRIBUTE, self::ATTRIBUTE_RECENTLY, self::ATTRIBUTE_VERY_RECENTLY], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$this->trustResolver->isFullFledged($token)) {
            //Remembered users are already known, so they only have to confirm their identity
            if ($this->trustResolver->isRememberMe($token)) {
                $vote?->requestReAuthentication($attribute);
            }
            return false;
        }

        //Impersonation wraps the original token, so we have to check how the impersonator logged in
        while ($token instanceof SwitchUserToken) {
            $token = $token->getOriginalToken();
        }

        if ($token instanceof ApiTokenAuthenticatedToken || $token instanceof OAuth2Token) {
            $vote?->addReason('This action requires an interactive login in the browser, API tokens are not allowed.');
            return false;
        }

        $sufficient = match ($attribute) {
            self::ATTRIBUTE_RECENTLY => $this->trustResolver->isAuthenticatedRecently($token),
            self::ATTRIBUTE_VERY_RECENTLY => $this->trustResolver->isAuthenticatedVeryRecently($token),
            default => true,
        };

        if (!$sufficient) {
            $vote?->addReason('The user has to confirm their identity again.');
            $vote?->requestReAuthentication($attribute);
            return false;
        }

        return true;
    }
}
