<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\EventSubscriber\UserSystem;

use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\HttpUtils;

/**
 * This event subscriber redirects a user to its settings page, when it needs to change its password or is enforced
 * to setup a 2FA method (enforcement can be set per group).
 * In this cases the user is unable to access sites other than the whitelisted (see ALLOWED_ROUTES).
 */
final class PasswordChangeNeededSubscriber implements EventSubscriberInterface
{
    /**
     * @var string[] The routes the user is allowed to access without being redirected.
     *               This should be only routes related to login/logout and user settings
     */
    public const ALLOWED_ROUTES = [
        '2fa_login',
        '2fa_login_check',
        'user_settings',
        //A security key can be used as 2FA method, so it must be possible to register one
        'webauthn_register',
        'webauthn_register_options',
        'logout',
    ];

    /**
     * @var string The route the user will redirected to, if he needs to change this password
     */
    public const REDIRECT_TARGET = 'user_settings';

    public function __construct(private readonly Security $security, private readonly HttpUtils $httpUtils)
    {
    }

    /**
     * This function is called when the kernel encounters a request.
     * It checks if the user must change its password or add an 2FA mehtod and redirect it to the user settings page,
     * if needed.
     */
    public function redirectToSettingsIfNeeded(RequestEvent $event): void
    {
        $user = $this->security->getUser();
        $request = $event->getRequest();

        if (!$event->isMainRequest()) {
            return;
        }
        if (!$user instanceof User) {
            return;
        }

        //The password and the 2FA methods of SAML users are managed by the identity provider, they can not change them here
        if ($user->isSamlUser()) {
            return;
        }

        //If the user is impersonated, we don't need to redirect him
        if ($this->security->isGranted('IS_IMPERSONATOR')) {
            return;
        }

        //Requests authenticated by an API token must not use the session
        $stateless = $this->security->getFirewallConfig($request)?->isStateless() === true;
        $tfa_redirect_needed = $stateless ? self::isTFAMissing($user) : self::TFARedirectNeeded($user, $request);

        //Abort if we dont need to redirect the user.
        if (!$user->isNeedPwChange() && !$tfa_redirect_needed) {
            return;
        }

        //Check for a whitelisted URL
        foreach (static::ALLOWED_ROUTES as $route) {
            //Dont do anything if we encounter an allowed route
            if ($this->httpUtils->checkRequestPath($request, $route)) {
                return;
            }
        }

        /* Dont redirect tree endpoints, as this would cause trouble and creates multiple flash
        warnigs for one page reload */
        if (str_contains($request->getUri(), '/tree/')) {
            return;
        }

        //The settings page can not be opened with an API token, so a redirect to it would be useless for API clients
        if ($stateless) {
            $event->setResponse($this->createErrorResponse($user->isNeedPwChange(), $tfa_redirect_needed));
            return;
        }

        /** @var Session $session */
        $session = $request->getSession();
        $flashBag = $session->getFlashBag();

        //Show appropriate message to user about the reason he was redirected
        if ($user->isNeedPwChange()) {
            $flashBag->add('warning', 'user.pw_change_needed.flash');
        }

        if ($tfa_redirect_needed) {
            $flashBag->add('warning', 'user.2fa_needed.flash');
        }

        $event->setResponse($this->httpUtils->createRedirectResponse($request, static::REDIRECT_TARGET));
    }

    /**
     * Creates the response for requests authenticated by an API token (in the RFC 7807 format, like the other API errors).
     */
    private function createErrorResponse(bool $pw_change_needed, bool $tfa_needed): JsonResponse
    {
        $details = [];
        if ($pw_change_needed) {
            $details[] = 'The password of the user has to be changed.';
        }
        if ($tfa_needed) {
            $details[] = 'The group of the user requires two-factor authentication, but the user has not set it up yet.';
        }
        $details[] = 'Log in to Part-DB in a browser to do this. Afterwards the API can be used again.';

        return new JsonResponse([
            'title' => 'User action required',
            'status' => Response::HTTP_FORBIDDEN,
            'detail' => implode(' ', $details),
        ], Response::HTTP_FORBIDDEN, ['Content-Type' => 'application/problem+json']);
    }

    /**
     * Check if a redirect because of a missing 2FA method is needed.
     * That is the case if the group of the user enforces 2FA, but the user has neither Google Authenticator nor an
     * U2F key setup.
     * The result is cached for some minutes in the session to prevent unnecessary database queries.
     *
     * @param User $user the user for which should be checked if it needs to be redirected
     *
     * @return bool true if the user needs to be redirected
     */
    public static function TFARedirectNeeded(User $user, Request $request): bool
    {
        //Check if when we have checked the user the last time
        $session = $request->getSession();
        $last_check = $session->get('tfa_redirect_check', 0);

        //If we have checked the user already in the last 10 minutes, we don't need to check it again
        if ($last_check > time() - 600) {
            return false;
        }

        //Otherwise we check the user again

        $result = self::isTFAMissing($user);

        //If no redirect is needed, we set the last check time to now
        if (!$result) {
            $session->set('tfa_redirect_check', time());
        }

        return $result;
    }

    /**
     * Check if the group of the user enforces 2FA, but the user has no 2FA method set up.
     */
    private static function isTFAMissing(User $user): bool
    {
        $tfa_enabled = $user->isWebAuthnAuthenticatorEnabled() || $user->isGoogleAuthenticatorEnabled();

        return $user->getGroup() instanceof Group && $user->getGroup()->isEnforce2FA() && !$tfa_enabled;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => 'redirectToSettingsIfNeeded',
        ];
    }
}
