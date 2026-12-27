<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Controller;

use App\Entity\UserSystem\User;
use App\Entity\UserSystem\WebauthnKey;
use App\Events\SecurityEvent;
use App\Events\SecurityEvents;
use App\Security\WebauthnLoginAuthenticator;
use App\Services\UserSystem\PasswordlessWebauthnManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @see \App\Tests\Controller\WebauthnPasswordlessTest
 */
#[Route(path: '/webauthn')]
final class WebauthnPasswordlessController extends AbstractController
{
    public function __construct(
        #[Autowire('%partdb.demo_mode%')]
        private readonly bool $demo_mode,
        private readonly PasswordlessWebauthnManager $webauthnManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * Returns the options, which the browser needs to use a key without knowing the user.
     */
    #[Route(path: '/login/options', name: 'webauthn_login_options', methods: ['POST'])]
    public function loginOptions(Request $request): JsonResponse
    {
        return JsonResponse::fromJsonString($this->webauthnManager->startAuthentication($request));
    }

    #[Route(path: '/login', name: WebauthnLoginAuthenticator::LOGIN_ROUTE, methods: ['POST'])]
    public function login(): never
    {
        throw new \LogicException('This route should be handled by the WebauthnLoginAuthenticator!');
    }

    /**
     * Allows an existing key to be used for passwordless logins, after the user has proven that it is suitable for this.
     */
    #[Route(path: '/passwordless/enable', name: 'webauthn_passwordless_enable', methods: ['POST'])]
    public function enable(Request $request): Response
    {
        $this->webauthnManager->denyUnlessAllowed();

        $user = $this->getUserForChange($request);
        if ($user === null) {
            return $this->redirectToRoute('user_settings');
        }

        try {
            $key = $this->webauthnManager->finishAuthentication($request, $request->request->getString('_auth_code'));
        } catch (\RuntimeException) {
            $key = null;
        }

        if ($key === null || $key->getUser() !== $user) {
            $this->addFlash('error', 'webauthn_passwordless.enable.error');
            return $this->redirectToRoute('user_settings');
        }

        $this->setPasswordlessLogin($key, $user, true);
        $this->addFlash('success', 'webauthn_passwordless.enable.success');

        return $this->redirectToRoute('user_settings');
    }

    /**
     * Restricts a key to be only usable as second factor.
     */
    #[Route(path: '/passwordless/disable', name: 'webauthn_passwordless_disable', methods: ['POST'])]
    public function disable(Request $request): Response
    {
        $user = $this->getUserForChange($request);
        if ($user === null) {
            return $this->redirectToRoute('user_settings');
        }

        $key = $this->entityManager->find(WebauthnKey::class, $request->request->getInt('key_id'));
        if ($key === null || $key->getUser() !== $user) {
            $this->addFlash('error', 'tfa_u2f.u2f_delete.not_existing');
            return $this->redirectToRoute('user_settings');
        }

        $this->setPasswordlessLogin($key, $user, false);
        $this->addFlash('success', 'webauthn_passwordless.disable.success');

        return $this->redirectToRoute('user_settings');
    }

    /**
     * Returns the current user, if they are allowed to change their keys. Null is returned if the CSRF token is invalid.
     */
    private function getUserForChange(Request $request): ?User
    {
        //When user change its settings, he should be logged in fully.
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY_IN_BROWSER');

        if ($this->demo_mode) {
            throw new \RuntimeException('You can not change security keys in demo mode');
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new \RuntimeException('This controller only works only for Part-DB User objects!');
        }

        if ($user->isSamlUser()) {
            throw new \RuntimeException('SAML users can not use security keys!');
        }

        if (!$this->isCsrfTokenValid('webauthn_passwordless'.$user->getID(), $request->request->getString('_token'))) {
            $this->addFlash('error', 'csfr_invalid');
            return null;
        }

        return $user;
    }

    private function setPasswordlessLogin(WebauthnKey $key, User $user, bool $enabled): void
    {
        if ($key->isPasswordlessLogin() === $enabled) {
            return;
        }

        $key->setPasswordlessLogin($enabled);
        $this->entityManager->flush();

        $this->eventDispatcher->dispatch(new SecurityEvent($user),
            $enabled ? SecurityEvents::PASSWORDLESS_ENABLED : SecurityEvents::PASSWORDLESS_DISABLED);
    }
}
