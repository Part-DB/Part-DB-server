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
use App\Services\UserSystem\PasswordlessWebauthnManager;
use App\Services\UserSystem\TFA\BackupCodeManager;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\TFAWebauthn\Services\TFAWebauthnRegistrationHelper;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function Symfony\Component\Translation\t;

class WebauthnKeyRegistrationController extends AbstractController
{
    public function __construct(
        #[Autowire('%partdb.demo_mode%')]
        private readonly bool $demo_mode,
        private readonly PasswordlessWebauthnManager $passwordlessManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly BackupCodeManager $backupCodeManager,
    )
    {
    }

    #[Route(path: '/webauthn/register', name: 'webauthn_register')]
    public function register(Request $request, TFAWebauthnRegistrationHelper $registrationHelper, EntityManagerInterface $em): Response
    {
        //This is security relevant, so the user must have confirmed their identity recently
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_RECENTLY_IN_BROWSER');

        if ($this->demo_mode) {
            throw new RuntimeException('You can not do 2FA things in demo mode');
        }

        $user = $this->getUser();

        if (!$user instanceof User) {
            throw new RuntimeException('This controller only works only for Part-DB User objects!');
        }

        if ($user->isSamlUser()) {
            throw new RuntimeException('You can not remove U2F keys from SAML users!');
        }

        //If form was submitted, check the auth response
        if ($request->getMethod() === 'POST') {
            $webauthnResponse = $request->request->getString('_auth_code');

            //Retrieve other data from the form, that you want to store with the key
            //The key was already created on the device, so shorten the name if it is too long for the database
            $keyName = mb_substr(trim($request->request->getString('keyName')), 0, 255);
            if ($keyName === '') {
                $keyName = 'Key ' . date('Y-m-d H:i:s');
            }

            $passwordless = $this->passwordlessManager->isActiveRegistrationPasswordless();

            //Check the response
            try {
                $new_key = $registrationHelper->checkRegistrationResponse($webauthnResponse);
            } catch (\Throwable) {
                //Malformed responses can also cause errors like a TypeError
                $this->addFlash('error', t('tfa_u2f.add_key.registration_error'));
                return $this->redirectToRoute('webauthn_register');
            }

            $user = $this->getUser();
            if (!$user instanceof User) {
                throw new RuntimeException('This controller only works only for Part-DB User objects!');
            }

            $keyEntity = WebauthnKey::fromRegistration($new_key);
            $keyEntity->setName($keyName);
            $keyEntity->setUser($user);
            //If this is true, the check above has ensured that the key is suitable
            $keyEntity->setPasswordlessLogin($passwordless);

            $em->persist($keyEntity);

            //Password logins need the key from now on, so the user needs a way to log in if the key gets lost
            $backup_codes_created = $user->getBackupCodes() === [];
            $this->backupCodeManager->enableBackupCodes($user);
            $em->flush();

            if ($passwordless) {
                $this->eventDispatcher->dispatch(new SecurityEvent($user), SecurityEvents::PASSWORDLESS_ENABLED);
            }

            $this->addFlash('success', t('tfa_u2f.add_key.success'));
            return $this->redirectToRoute('user_settings', $backup_codes_created ? ['backup_codes_created' => 1] : []);
        }


        return $this->render('security/webauthn/webauthn_register.html.twig');
    }

    /**
     * Returns the options, which the browser needs to create a new key.
     */
    #[Route(path: '/webauthn/register/options', name: 'webauthn_register_options', methods: ['POST'])]
    public function registerOptions(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY_IN_BROWSER');

        $user = $this->getUser();
        if ($this->demo_mode || !$user instanceof User || $user->isSamlUser()) {
            throw $this->createAccessDeniedException('This user can not register security keys!');
        }

        return JsonResponse::fromJsonString(
            $this->passwordlessManager->startRegistration($request->request->getBoolean('passwordless'))
        );
    }
}
