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

use App\Entity\LabelSystem\LabelProfile;
use App\Security\Voter\HasAccessPermissionsVoter;
use App\Security\Voter\LabelProfileVoter;
use App\Security\Voter\PermissionVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(PermissionVoter::class)]
#[CoversClass(HasAccessPermissionsVoter::class)]
#[CoversClass(LabelProfileVoter::class)]
final class PermissionVoterTest extends AbstractVoterTestCase
{
    public function testPermissionAttribute(): void
    {
        $this->loginAs($this->createUser(100, ['parts' => ['read'], 'system' => ['show_logs']]));

        $this->assertGranted('@parts.read', null);
        $this->assertGranted('@system.show_logs', null);
        $this->assertDenied('@parts.edit', null);
        $this->assertDenied('@categories.read', null);
    }

    public function testPermissionAttributeIgnoresSubject(): void
    {
        $this->loginAs($this->createUser(100, ['parts' => ['read']]));
        $this->assertGranted('@parts.read', new LabelProfile());
    }

    public function testInvalidPermissionAttributeThrows(): void
    {
        $this->loginAs($this->createUser(100));

        $this->expectException(\RuntimeException::class);
        $this->isGranted('@parts.not_existing', null);
    }

    public function testDisabledUserIsDeniedPermissionAttribute(): void
    {
        $user = $this->createUser(100, ['parts' => true]);
        $user->setDisabled(true);
        $this->loginAs($user);

        $this->assertDenied('@parts.read', null);
    }

    public function testHasAccessPermissions(): void
    {
        $this->loginAs($this->createUser(100));
        $this->assertDenied(HasAccessPermissionsVoter::ROLE, null);

        $this->loginAs($this->createUser(100, ['footprints' => ['read']]));
        $this->assertGranted(HasAccessPermissionsVoter::ROLE, null);
    }

    public static function labelProfileOperationProvider(): \Iterator
    {
        yield ['read', 'read_profiles'];
        yield ['create', 'create_profiles'];
        yield ['edit', 'edit_profiles'];
        yield ['delete', 'delete_profiles'];
        yield ['show_history', 'show_history'];
        yield ['revert_element', 'revert_element'];
        yield ['import', 'import'];
    }

    #[DataProvider('labelProfileOperationProvider')]
    public function testLabelProfileMapsToLabelsPermission(string $attribute, string $operation): void
    {
        $this->loginAs($this->createUser(100, ['labels' => [$operation]]));
        $this->assertGranted($attribute, new LabelProfile());
        $this->assertGranted($attribute, LabelProfile::class);

        $user = $this->createUser(100);
        $this->permissionManager->setAllOperationsOfPermissionExcept($user, 'labels', true, [$operation]);
        $this->loginAs($user);
        $this->assertDenied($attribute, new LabelProfile());
    }
}
