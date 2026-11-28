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

use App\Entity\Attachments\AttachmentType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartCustomState;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Currency;
use App\Entity\ProjectSystem\Project;
use App\Entity\UserSystem\Group;
use App\Security\Voter\GroupVoter;
use App\Security\Voter\PartVoter;
use App\Security\Voter\StructureVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the voters that map an entity class directly onto one permission: StructureVoter, PartVoter and GroupVoter.
 */
#[CoversClass(StructureVoter::class)]
#[CoversClass(PartVoter::class)]
#[CoversClass(GroupVoter::class)]
final class StructureVoterTest extends AbstractVoterTestCase
{
    public static function entityPermissionProvider(): \Iterator
    {
        yield [AttachmentType::class, 'attachment_types'];
        yield [Category::class, 'categories'];
        yield [Project::class, 'projects'];
        yield [Footprint::class, 'footprints'];
        yield [Manufacturer::class, 'manufacturers'];
        yield [StorageLocation::class, 'storelocations'];
        yield [Supplier::class, 'suppliers'];
        yield [Currency::class, 'currencies'];
        yield [MeasurementUnit::class, 'measurement_units'];
        yield [PartCustomState::class, 'part_custom_states'];
        yield [Part::class, 'parts'];
        yield [Group::class, 'groups'];
    }

    #[DataProvider('entityPermissionProvider')]
    public function testObjectSubjectUsesMatchingPermission(string $class, string $permission): void
    {
        $this->loginAs($this->createUser(100, [$permission => ['read']]));
        $entity = new $class();

        $this->assertGranted('read', $entity);
        $this->assertDenied('edit', $entity);
        $this->assertDenied('delete', $entity);
    }

    #[DataProvider('entityPermissionProvider')]
    public function testClassStringSubjectUsesMatchingPermission(string $class, string $permission): void
    {
        $this->loginAs($this->createUser(100, [$permission => ['read', 'edit']]));

        $this->assertGranted('read', $class);
        $this->assertGranted('edit', $class);
        $this->assertDenied('delete', $class);
    }

    #[DataProvider('entityPermissionProvider')]
    public function testOtherPermissionsDoNotLeak(string $class, string $permission): void
    {
        //Allow everything except the permission belonging to the entity
        $user = $this->createUser(100);
        $this->permissionManager->setAllPermissions($user, true);
        $this->permissionManager->setAllOperationsOfPermission($user, $permission, false);
        $this->loginAs($user);

        $this->assertDenied('read', new $class());
        $this->assertDenied('edit', $class);
    }

    public function testSubclassIsMappedToParentPermission(): void
    {
        $subclass = new class() extends Category {};

        $this->loginAs($this->createUser(100, ['categories' => ['read']]));
        $this->assertGranted('read', $subclass);
        $this->assertGranted('read', $subclass::class);
    }

    public function testDisabledUserIsDeniedEverything(): void
    {
        $user = $this->createUser(100, ['categories' => true, 'parts' => true]);
        $user->setDisabled(true);
        $this->loginAs($user);

        $this->assertDenied('read', new Category());
        $this->assertDenied('read', Part::class);
    }

    public function testUnknownOperationIsDenied(): void
    {
        $user = $this->createUser(100);
        $this->permissionManager->setAllPermissions($user, true);
        $this->loginAs($user);

        //No voter supports this operation, so access is denied
        $this->assertDenied('not_existing_operation', new Category());
        $this->assertDenied('not_existing_operation', new Part());
    }
}
