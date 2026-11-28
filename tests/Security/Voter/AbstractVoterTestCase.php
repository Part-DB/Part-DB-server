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

namespace App\Tests\Security\Voter;

use App\Entity\Base\AbstractDBElement;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Base class for voter tests. Builds in-memory users with explicit permissions, logs them in via the token storage
 * (voters that delegate to the owning element use Security::isGranted(), which reads the token storage) and runs
 * the real access decision manager, so that every registered voter takes part in the decision.
 */
abstract class AbstractVoterTestCase extends KernelTestCase
{
    protected ?PermissionManager $permissionManager = null;
    private ?AuthorizationCheckerInterface $authorizationChecker = null;
    private ?TokenStorageInterface $tokenStorage = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->permissionManager = $container->get(PermissionManager::class);
        $this->authorizationChecker = $container->get('security.authorization_checker');
        $this->tokenStorage = $container->get('security.token_storage');
    }

    /**
     * Creates a user (without a group) with the given ID, where all permissions are explicitly denied, except the
     * given allowed ones.
     * @param  array<string, list<string>|true>  $allowed  Map of permission name => list of allowed operations, or true to allow all operations
     */
    protected function createUser(int $id, array $allowed = [], string $name = 'voter_test_user'): User
    {
        $user = new User();
        $user->setName($name);
        $this->setEntityId($user, $id);

        $this->permissionManager->setAllPermissions($user, false);
        foreach ($allowed as $permission => $operations) {
            if ($operations === true) {
                $this->permissionManager->setAllOperationsOfPermission($user, $permission, true);
                continue;
            }
            foreach ($operations as $operation) {
                $this->permissionManager->setPermission($user, $permission, $operation, true);
            }
        }

        return $user;
    }

    protected function loginAs(User $user): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    protected function isGranted(string $attribute, mixed $subject): bool
    {
        return $this->authorizationChecker->isGranted($attribute, $subject);
    }

    protected function assertGranted(string $attribute, mixed $subject, string $message = ''): void
    {
        self::assertTrue($this->isGranted($attribute, $subject), $message ?: sprintf('Expected "%s" to be granted.', $attribute));
    }

    protected function assertDenied(string $attribute, mixed $subject, string $message = ''): void
    {
        self::assertFalse($this->isGranted($attribute, $subject), $message ?: sprintf('Expected "%s" to be denied.', $attribute));
    }

    protected function setEntityId(AbstractDBElement $entity, int $id): void
    {
        $reflection = new \ReflectionProperty(AbstractDBElement::class, 'id');
        $reflection->setValue($entity, $id);
    }
}
