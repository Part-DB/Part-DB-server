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
namespace App\Services\UserSystem;

use App\Entity\UserSystem\User;
use App\Entity\UserSystem\WebauthnKey;
use App\Settings\SystemSettings\SecuritySettings;
use Doctrine\ORM\EntityManagerInterface;
use Jbtronics\TFAWebauthn\Services\Helpers\WebAuthnRequestStorage;
use Jbtronics\TFAWebauthn\Services\TFAWebauthnRegistrationHelper;
use Jbtronics\TFAWebauthn\Services\WebauthnProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Handles the webauthn ceremonies for keys, which are used as the only factor to log in.
 *
 * In contrast to the usage as second factor, the user is not known beforehand. So the key has to be a discoverable
 * credential (it tells us the user), and it must verify the user by a PIN or biometrics.
 * @see \App\Tests\Controller\WebauthnPasswordlessTest
 */
final readonly class PasswordlessWebauthnManager
{
    private const SESSION_KEY = 'webauthn_passwordless_request';

    public function __construct(
        #[Autowire(service: 'jbtronics_webauthn_tfa.webauthn_provider')]
        private WebauthnProvider $webauthnProvider,
        #[Autowire(service: 'jbtronics_webauthn_tfa.webauthn_request_storage')]
        private WebAuthnRequestStorage $requestStorage,
        private TFAWebauthnRegistrationHelper $registrationHelper,
        private EntityManagerInterface $entityManager,
        /** @var positive-int */
        #[Autowire(param: 'jbtronics_webauthn_tfa.timeout')]
        private int $timeout,
        private SecuritySettings $settings,
    ) {
    }

    /**
     * Whether the administrator allows passwordless logins on this instance.
     * If not, the keys keep their setting, but can only be used as second factor.
     */
    public function isAllowed(): bool
    {
        return $this->settings->allowPasswordlessLogin;
    }

    /**
     * @throws AccessDeniedException if passwordless logins are not allowed on this instance
     */
    public function denyUnlessAllowed(): void
    {
        if (!$this->isAllowed()) {
            throw new AccessDeniedException('Passwordless logins are not allowed on this instance.');
        }
    }

    /**
     * Starts the registration of a new key for the current user, and returns the options for the browser as JSON.
     * @param bool $passwordless Whether the new key has to be usable for passwordless logins
     */
    public function startRegistration(bool $passwordless): string
    {
        if ($passwordless) {
            $this->denyUnlessAllowed();
        }

        $options = $this->registrationHelper->generateRegistrationRequest();

        if ($passwordless) {
            $options->authenticatorSelection = AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            );
            $this->requestStorage->setActiveRegistrationRequest($options);
        }

        return $this->serialize($options);
    }

    /**
     * Whether the registration, which is currently active, enforces that the key can be used for passwordless logins.
     * This must be used instead of data sent by the browser, as only these options are checked against the response.
     */
    public function isActiveRegistrationPasswordless(): bool
    {
        $selection = $this->requestStorage->getActiveRegistrationRequest()?->authenticatorSelection;

        return $this->isAllowed()
            && $selection !== null
            && $selection->userVerification === AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED
            && $selection->residentKey === AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED;
    }

    /**
     * Starts an authentication without knowing the user, and returns the options for the browser as JSON.
     */
    public function startAuthentication(Request $request): string
    {
        $this->denyUnlessAllowed();

        $json = $this->serialize(PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $this->webauthnProvider->getPublicKeyCredentialRpEntity()->id,
            //No allowed credentials are given, so only discoverable credentials can answer this request
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: $this->timeout,
        ));

        $request->getSession()->set(self::SESSION_KEY, $json);

        return $json;
    }

    /**
     * Checks the response of the browser to the active authentication request, and returns the key that was used.
     * This does not check, if the key is allowed to be used for passwordless logins!
     *
     * @throws \RuntimeException if the response is not valid
     */
    public function finishAuthentication(Request $request, string $response): WebauthnKey
    {
        //Every challenge must only be usable once, no matter if the check succeeds
        $stored = $request->getSession()->remove(self::SESSION_KEY);
        if (!is_string($stored)) {
            throw new \RuntimeException('There is no active authentication request.');
        }

        try {
            $serializer = $this->webauthnProvider->getWebauthnSerializer();
            $options = $serializer->deserialize($stored, PublicKeyCredentialRequestOptions::class, 'json');
            $credential = $serializer->deserialize($response, PublicKeyCredential::class, 'json');

            if (!$credential instanceof PublicKeyCredential || !$credential->response instanceof AuthenticatorAssertionResponse) {
                throw new \RuntimeException('The response is not a webauthn assertion.');
            }

            //The library also accepts subdomains, which might not be under the control of the operator of this instance
            $origin_host = parse_url($credential->response->clientDataJSON->origin, PHP_URL_HOST);
            if (!is_string($origin_host) || strcasecmp($origin_host, $request->getHost()) !== 0) {
                throw new \RuntimeException('The response was created for another host.');
            }

            $key = $this->findKey($credential->rawId, $credential->response->userHandle);
            if ($key === null) {
                throw new \RuntimeException('The used key is not known.');
            }

            $this->webauthnProvider->getAuthenticatorAssertionResponseValidator()->check(
                $key,
                $credential->response,
                $options,
                $request->getHost(),
                null, //The user was not identified before, this enforces that the authenticator tells us the user
            );
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Invalid webauthn response: '.$exception->getMessage(), 0, $exception);
        }

        //Also saves the new signature counter
        $key->updateLastTimeUsed();
        $this->entityManager->flush();

        return $key;
    }

    /**
     * Finds the key with the given ID that belongs to the user with the given handle.
     */
    private function findKey(string $credential_id, ?string $user_handle): ?WebauthnKey
    {
        if ($user_handle === null || $user_handle === '') {
            return null;
        }

        //The ID is chosen by the authenticator, so somebody could register a key with the ID of another user's key.
        //Databases might also compare the (base64 encoded) ID case-insensitive, so we have to check for an exact match.
        foreach ($this->entityManager->getRepository(WebauthnKey::class)->findBy(['publicKeyCredentialId' => $credential_id]) as $key) {
            if ($key->getUser() instanceof User
                && hash_equals($key->publicKeyCredentialId, $credential_id)
                && hash_equals($key->userHandle, $user_handle)) {
                return $key;
            }
        }

        return null;
    }

    private function serialize(PublicKeyCredentialOptions $options): string
    {
        return $this->webauthnProvider->getWebauthnSerializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);
    }
}
