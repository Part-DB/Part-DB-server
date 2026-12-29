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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\AttributesBasedUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Loads the user for a login via OpenID Connect, and creates or updates it based on the claims of the provider.
 * Besides the login, OIDC users are handled exactly like SAML users (they are marked as such in the database).
 *
 * @see \App\Tests\Security\OidcLoginTest
 * @implements AttributesBasedUserProviderInterface<User>
 */
final readonly class OidcUserProvider implements AttributesBasedUserProviderInterface
{
    /** Maps the OIDC standard claims to the names of the SAML attributes */
    private const CLAIM_TO_ATTRIBUTE = [
        'email' => 'email',
        'given_name' => 'firstName',
        'family_name' => 'lastName',
        'department' => 'department',
    ];

    private array $roleMapping;

    public function __construct(
        private EntityManagerInterface $em,
        private SamlUserFactory $userFactory,
        #[Autowire(env: 'json:OIDC_ROLE_MAPPING')]
        ?array $roleMapping,
        #[Autowire(env: 'string:OIDC_ROLES_CLAIM')]
        private string $rolesClaim,
        #[Autowire(env: 'bool:OIDC_UPDATE_GROUP_ON_LOGIN')]
        private bool $updateGroupOnLogin,
    ) {
        $this->roleMapping = $roleMapping ?? [];
    }

    /**
     * @param  array<string, mixed>  $attributes The claims of the user
     */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['name' => $identifier]);

        //Without claims this is not a login, so there is nothing to create or update
        if ($attributes === []) {
            if ($user === null) {
                $exception = new UserNotFoundException();
                $exception->setUserIdentifier($identifier);
                throw $exception;
            }

            return $user;
        }

        $samlAttributes = $this->claimsToSamlAttributes($attributes);

        if ($user === null) {
            $user = $this->userFactory->createUser($identifier, $samlAttributes, $this->roleMapping);
            $this->em->persist($user);
        } elseif ($user->isSamlUser()) {
            $user->setSamlAttributes($samlAttributes);
            if ($this->updateGroupOnLogin) {
                $user->setGroup($this->userFactory->mapSAMLAttributesToLocalGroup($samlAttributes, $this->roleMapping));
            }
        } else {
            //The login of local users is rejected by EnsureSAMLUserForSAMLLoginChecker, so never change anything on them
            return $user;
        }

        $this->em->flush();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array<string, list<string>>
     */
    private function claimsToSamlAttributes(array $claims): array
    {
        $attributes = [];
        foreach (self::CLAIM_TO_ATTRIBUTE as $claim => $attribute) {
            if (is_string($claims[$claim] ?? null)) {
                $attributes[$attribute] = [$claims[$claim]];
            }
        }

        $attributes['group'] = $this->extractRoles($claims[$this->rolesClaim] ?? []);

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function extractRoles(mixed $claim): array
    {
        //Some providers send a plain string, if the user has only one role
        $claim = (array) $claim;

        $roles = array_filter($claim, is_scalar(...));
        //Zitadel uses the roles as keys of an object, with the organizations granting the role as values
        if (!array_is_list($claim)) {
            $roles = [...array_values($roles), ...array_keys(array_filter($claim, is_array(...)))];
        }

        return array_values(array_map(strval(...), $roles));
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        throw new UnsupportedUserException('Users are refreshed by the default user provider.');
    }

    public function supportsClass(string $class): bool
    {
        //This provider is only used for the login. Afterward, the users are refreshed by the default user provider
        return false;
    }
}
