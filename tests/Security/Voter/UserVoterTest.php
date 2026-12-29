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

use App\Entity\UserSystem\User;
use App\Security\Voter\ImpersonateUserVoter;
use App\Security\Voter\UserVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authorization\AccessDecision;

#[CoversClass(UserVoter::class)]
#[CoversClass(ImpersonateUserVoter::class)]
final class UserVoterTest extends AbstractVoterTestCase
{
    public function testInfoIsAllowedForEveryLoggedInUser(): void
    {
        $this->loginAs($this->createUser(100));
        $this->assertGranted('info', $this->createUser(200, name: 'other'));
        $this->assertGranted('info', User::class);
    }

    public function testInfoForAnonymousUserNeedsReadPermission(): void
    {
        $other = $this->createUser(200, name: 'other');

        $this->loginAs($this->createUser(User::ID_ANONYMOUS, name: 'anonymous'));
        $this->assertDenied('info', $other);

        $this->loginAs($this->createUser(User::ID_ANONYMOUS, ['users' => ['read']], 'anonymous'));
        $this->assertGranted('info', $other);
    }

    public function testEditSelfUsesSelfPermissions(): void
    {
        $user = $this->createUser(100, ['self' => ['edit_infos']]);
        $this->loginAs($user);
        $this->assertGranted('edit', $user);
        //Self permissions do not apply to other users
        $this->assertDenied('edit', $this->createUser(200, name: 'other'));

        $user = $this->createUser(100, ['self' => ['edit_username']]);
        $this->loginAs($user);
        $this->assertGranted('edit', $user);
    }

    public static function usersEditOperationProvider(): \Iterator
    {
        yield ['edit_infos'];
        yield ['edit_username'];
        yield ['edit_permissions'];
        yield ['set_password'];
    }

    #[DataProvider('usersEditOperationProvider')]
    public function testEditOtherUserNeedsAnyUsersEditPermission(string $operation): void
    {
        $other = $this->createUser(200, name: 'other');

        $this->loginAs($this->createUser(100, ['users' => [$operation]]));
        $this->assertGranted('edit', $other);
        $this->assertGranted('edit', User::class);
    }

    public function testEditOtherUserIsDeniedWithoutUsersPermission(): void
    {
        $this->loginAs($this->createUser(100, ['users' => ['read', 'show_history'], 'self' => true]));
        $this->assertDenied('edit', $this->createUser(200, name: 'other'));
    }

    public function testRevertNeedsEditPermissionsPermission(): void
    {
        $this->loginAs($this->createUser(100, ['users' => ['revert_element']]));
        $this->assertDenied('revert_element', User::class);

        $this->loginAs($this->createUser(100, ['users' => ['revert_element', 'edit_permissions']]));
        $this->assertGranted('revert_element', User::class);
    }

    public function testDeniedRevertExplainsAllMissingPermissions(): void
    {
        $decision = new AccessDecision();
        $this->loginAs($this->createUser(100, ['users' => ['revert_element']]));
        self::assertFalse(self::getContainer()->get(Security::class)->isGranted('revert_element', User::class, $decision));
        self::assertStringContainsString('(users.edit_permissions)', $decision->getMessage());
        self::assertStringContainsString('Reverting a user requires', $decision->getMessage());
        self::assertStringNotContainsString('(users.revert_element)', $decision->getMessage());

        $decision = new AccessDecision();
        $this->loginAs($this->createUser(100));
        self::assertFalse(self::getContainer()->get(Security::class)->isGranted('revert_element', User::class, $decision));
        self::assertStringContainsString('(users.edit_permissions)', $decision->getMessage());
        self::assertStringContainsString('(users.revert_element)', $decision->getMessage());
    }

    public function testSelfOperationFallsBackToUsersPermission(): void
    {
        $user = $this->createUser(100, ['self' => ['edit_infos']]);
        $this->loginAs($user);
        $this->assertGranted('edit_infos', $user);
        $this->assertDenied('edit_infos', $this->createUser(200, name: 'other'));

        //If the self permission is not granted, the users permission is used
        $user = $this->createUser(100, ['users' => ['edit_infos']]);
        $this->loginAs($user);
        $this->assertGranted('edit_infos', $user);
        $this->assertGranted('edit_infos', $this->createUser(200, name: 'other'));
    }

    public function testSelfOnlyOperationIsDeniedForOtherUsers(): void
    {
        $user = $this->createUser(100, ['self' => ['show_permissions'], 'users' => true]);
        $this->loginAs($user);

        $this->assertGranted('show_permissions', $user);
        //show_permissions is not an operation of the users permission, so it can never be granted for other users
        $this->assertDenied('show_permissions', $this->createUser(200, name: 'other'));
    }

    public function testUsersOperationsOnOtherUsers(): void
    {
        $other = $this->createUser(200, name: 'other');

        $this->loginAs($this->createUser(100, ['users' => ['read', 'delete']]));
        $this->assertGranted('read', $other);
        $this->assertGranted('delete', $other);
        $this->assertDenied('edit_permissions', $other);
        $this->assertDenied('create', User::class);
    }

    public function testUserIsMatchedById(): void
    {
        $user = $this->createUser(100, ['self' => ['show_permissions']]);
        $this->loginAs($user);

        //Another instance representing the same user (e.g. reloaded from DB) is still recognized as self
        $this->assertGranted('show_permissions', $this->createUser(100));
    }

    public function testImpersonateNeedsImpersonatePermission(): void
    {
        //The target needs at least one permission, otherwise impersonation is always blocked
        $other = $this->createUser(200, ['parts' => ['read']], name: 'other');

        $this->loginAs($this->createUser(100, ['users' => ['set_password', 'edit_permissions', 'read']]));
        $this->assertDenied('CAN_SWITCH_USER', $other);

        $this->loginAs($this->createUser(100, ['users' => ['impersonate']]));
        $this->assertGranted('CAN_SWITCH_USER', $other);
    }

    public function testCannotImpersonateUserWithoutPermissions(): void
    {
        $other = $this->createUser(200, name: 'other');

        $this->loginAs($this->createUser(100, ['users' => ['impersonate']]));
        $this->assertDenied('CAN_SWITCH_USER', $other);
    }

    public function testEditSelfFallsBackToUsersPermissions(): void
    {
        $user = $this->createUser(100, ['users' => ['edit_permissions']]);
        $this->loginAs($user);
        $this->assertGranted('edit', $user);

        $user = $this->createUser(100, ['users' => ['read']]);
        $this->loginAs($user);
        $this->assertDenied('edit', $user);
    }

    public function testCannotImpersonateDisabledUser(): void
    {
        $other = $this->createUser(200, ['parts' => ['read']], name: 'other');
        $other->setDisabled(true);

        $this->loginAs($this->createUser(100, ['users' => ['impersonate']]));
        $this->assertDenied('CAN_SWITCH_USER', $other);
    }
}
