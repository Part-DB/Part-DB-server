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

use App\Entity\UserSystem\User;
use Nbgrp\OneloginSamlBundle\Onelogin\AuthRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

use function Symfony\Component\Translation\t;

/**
 * Asks a logged-in user to confirm their identity, if a sensitive action requires a recent login ("sudo mode").
 * Afterward, the user is redirected back to the page they came from.
 *
 * @see \App\Tests\Security\ReAuthenticationTest
 */
final readonly class ReAuthenticationEntryPoint implements ReAuthenticationEntryPointInterface
{
    use TargetPathTrait;

    private const FIREWALL = 'main';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        //Only needed for SAML users, so do not build the SAML services on every request
        #[Autowire(service: AuthRegistryInterface::class, lazy: true)]
        private AuthRegistryInterface $samlAuthRegistry,
        #[Autowire('%partdb.saml.enabled%')]
        private bool $samlEnabled,
        #[Autowire(service: 'security.authenticator.oidc_login.main', lazy: ReAuthenticationEntryPointInterface::class)]
        private ReAuthenticationEntryPointInterface $oidcAuthenticator,
        #[Autowire('%partdb.oidc.enabled%')]
        private bool $oidcEnabled,
    ) {
    }

    public function startReAuthentication(Request $request, TokenInterface $token): Response
    {
        if (AuthenticationEntryPoint::isJSONRequest($request)) {
            return new JsonResponse([
                'title' => 'Forbidden',
                'detail' => 'You have to confirm your identity by logging in again.',
            ], Response::HTTP_FORBIDDEN);
        }

        $session = $request->getSession();

        //The request can not be repeated automatically, so return the user to the page where they started the action
        if (!$request->isMethodSafe()) {
            $this->saveTargetPath($session, self::FIREWALL, $this->getRefererOnSameHost($request) ?? $this->urlGenerator->generate('homepage'));

            if ($session instanceof Session) {
                $session->getFlashBag()->add('warning', t('login.confirm_identity.repeat_action'));
            }
        }

        if ($token instanceof SwitchUserToken) {
            //The impersonator has to confirm their own identity, which ends the impersonation. The page they wanted to
            //access would then show their own account, so do not return there.
            $token = $token->getOriginalToken();
            $this->saveTargetPath($session, self::FIREWALL, $this->urlGenerator->generate('homepage'));
        }

        $user = $token->getUser();
        $isSsoUser = $user instanceof User && $user->isSamlUser();
        if ($this->oidcEnabled && $isSsoUser) {
            return $this->oidcAuthenticator->startReAuthentication($request, $token);
        }
        if ($this->samlEnabled && $isSsoUser) {
            //SSO users have no password in Part-DB. Tell the identity provider to not just reuse its existing session
            return new RedirectResponse($this->samlAuthRegistry->getDefaultService()->login(
                returnTo: $this->getTargetPath($session, self::FIREWALL),
                forceAuthn: true,
                stay: true,
            ));
        }

        //These are read by the login page
        $session->set(SecurityRequestAttributes::LAST_USERNAME, $token->getUserIdentifier());
        $session->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, $request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));

        return new RedirectResponse($this->urlGenerator->generate('login'));
    }

    private function getRefererOnSameHost(Request $request): ?string
    {
        $referer = $request->headers->get('Referer', '');

        return str_starts_with($referer, $request->getSchemeAndHttpHost().'/') ? $referer : null;
    }
}
