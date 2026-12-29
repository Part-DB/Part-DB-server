<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Services\UserSystem;

use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\PermissionData;
use App\Entity\UserSystem\User;
use App\Security\Interfaces\HasPermissionsInterface;
use App\Services\UserSystem\PermissionManager;
use App\Services\UserSystem\PermissionSchemaUpdater;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class TestPermissionHolder implements HasPermissionsInterface
{
    public function __construct(private readonly PermissionData $perm_data)
    {
    }

    public function getPermissions(): PermissionData
    {
        return $this->perm_data;
    }
}

final class PermissionSchemaUpdaterTest extends WebTestCase
{
    /**
     * @var PermissionSchemaUpdater
     */
    protected $service;

    public function setUp(): void
    {
        self::bootKernel();

        $this->service = self::getContainer()->get(PermissionSchemaUpdater::class);
    }

    public function testIsSchemaUpdateNeeded(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(0);
        $user = new TestPermissionHolder($perm_data);

        //With schema version 0, an update should be needed
        self::assertTrue($this->service->isSchemaUpdateNeeded($user));

        //With a very high scheme number no update should be needed
        $perm_data->setSchemaVersion(123456);
        self::assertFalse($this->service->isSchemaUpdateNeeded($user));
    }

    public function testUpgradeSchema(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(0);
        $user = new TestPermissionHolder($perm_data);

        //With schema version 0, an update should be done and the schema version should be updated
        self::assertTrue($this->service->upgradeSchema($user));
        self::assertSame(PermissionData::CURRENT_SCHEMA_VERSION, $user->getPermissions()->getSchemaVersion());

        //If we redo it with the same schema version, no update should be done
        self::assertFalse($this->service->upgradeSchema($user));
    }

    public function testUpgradeSchemaToVersion1(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(0);
        $perm_data->setPermissionValue('parts', 'edit', PermissionData::ALLOW);
        $user = new TestPermissionHolder($perm_data);

        //Do an upgrade and afterward the move, add, and withdraw permissions should be set to ALLOW
        self::assertTrue($this->service->upgradeSchema($user, 1));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'move'));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'add'));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'withdraw'));
    }

    public function testUpgradeSchemaToVersion2(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(1);
        $perm_data->setPermissionValue('devices', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('devices', 'edit', PermissionData::INHERIT);
        $perm_data->setPermissionValue('devices', 'delete', PermissionData::DISALLOW);
        $user = new TestPermissionHolder($perm_data);

        //After the upgrade all operations should be available under the name "projects" with the same values
        self::assertTrue($this->service->upgradeSchema($user, 2));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('projects', 'read'));
        self::assertSame(PermissionData::INHERIT, $user->getPermissions()->getPermissionValue('projects', 'edit'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('projects', 'delete'));
    }

    public function testUpgradeSchemaToVersion3(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(2);
        $perm_data->setPermissionValue('system', 'server_infos', PermissionData::ALLOW);

        $user = new TestPermissionHolder($perm_data);

        //After the upgrade the server.show_updates should be set to ALLOW
        self::assertTrue($this->service->upgradeSchema($user, 3));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('system', 'show_updates'));
    }

    public function testUpgradeSchemaToVersion5(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(4);
        $perm_data->setPermissionValue('parts_stock', 'withdraw', PermissionData::ALLOW);
        $perm_data->setPermissionValue('projects', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('projects', 'edit', PermissionData::DISALLOW);
        $user = new TestPermissionHolder($perm_data);

        self::assertTrue($this->service->upgradeSchema($user, 5));
        $permissions = $user->getPermissions();

        //Whoever may withdraw stock may also reserve and release it
        self::assertSame(PermissionData::ALLOW, $permissions->getPermissionValue('parts_stock', 'reserve'));
        self::assertSame(PermissionData::ALLOW, $permissions->getPermissionValue('parts_stock', 'release'));

        //Both allow and deny of the projects permission are copied, undefined values stay inherited
        self::assertSame(PermissionData::ALLOW, $permissions->getPermissionValue('planned_builds', 'read'));
        self::assertSame(PermissionData::DISALLOW, $permissions->getPermissionValue('planned_builds', 'edit'));
        self::assertSame(PermissionData::INHERIT, $permissions->getPermissionValue('planned_builds', 'delete'));
    }

    public function testUpgradeSchemaToVersion5KeepsExistingValues(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(4);
        $perm_data->setPermissionValue('parts_stock', 'withdraw', PermissionData::ALLOW);
        $perm_data->setPermissionValue('parts_stock', 'reserve', PermissionData::DISALLOW);
        $perm_data->setPermissionValue('projects', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('planned_builds', 'read', PermissionData::DISALLOW);
        $user = new TestPermissionHolder($perm_data);

        self::assertTrue($this->service->upgradeSchema($user, 5));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('planned_builds', 'read'));
    }

    /**
     * Creates a user (with schema version 4) in a group (with schema version 4) with the given stock permissions.
     * @param  array<string, bool|null>  $group_values
     * @param  array<string, bool|null>  $user_values
     */
    private function createUserInGroup(array $group_values, array $user_values): User
    {
        $group = new Group();
        $group->getPermissions()->setSchemaVersion(4);
        foreach ($group_values as $operation => $value) {
            $group->getPermissions()->setPermissionValue('parts_stock', $operation, $value);
        }

        $user = new User();
        $user->getPermissions()->setSchemaVersion(4);
        foreach ($user_values as $operation => $value) {
            $user->getPermissions()->setPermissionValue('parts_stock', $operation, $value);
        }
        $user->setGroup($group);

        return $user;
    }

    public function testUpgradeSchemaToVersion5DoesNotLetDeniedMembersInheritReservations(): void
    {
        //The group may withdraw, but not add. The user may not withdraw, and inherits the denied add.
        $user = $this->createUserInGroup(
            ['withdraw' => PermissionData::ALLOW, 'add' => PermissionData::DISALLOW],
            ['withdraw' => PermissionData::DISALLOW]
        );

        self::assertTrue($this->service->userUpgradeSchemaRecursively($user, 5));

        //The group may reserve, as it may withdraw
        self::assertSame(PermissionData::ALLOW, $user->getGroup()->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
        //The user may not withdraw, so it must not inherit that from the group
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'release'));
    }

    public function testUpgradeSchemaToVersion5DoesNotLetUsersWhoMayOnlyAddReserve(): void
    {
        //Reserving stock takes it away from everyone else (like withdrawing it), so adding stock is not enough
        $user = $this->createUserInGroup(
            ['withdraw' => PermissionData::ALLOW],
            ['withdraw' => PermissionData::DISALLOW, 'add' => PermissionData::ALLOW]
        );
        $parent = new Group();
        $parent->getPermissions()->setSchemaVersion(4);
        $parent->getPermissions()->setPermissionValue('parts_stock', 'add', PermissionData::ALLOW);
        $user->getGroup()->setParent($parent);

        self::assertTrue($this->service->userUpgradeSchemaRecursively($user, 5));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('parts_stock', 'release'));
        //The parent group neither allows nor denies withdrawing, so it does not set reserving either
        self::assertSame(PermissionData::INHERIT, $parent->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
    }

    public function testUpgradeSchemaToVersion5KeepsInheritingIfNothingIsSetOnTheUser(): void
    {
        $user = $this->createUserInGroup(['withdraw' => PermissionData::ALLOW], []);

        $this->service->userUpgradeSchemaRecursively($user, 5);

        //The user can still be changed together with its group
        self::assertSame(PermissionData::INHERIT, $user->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
        self::assertSame(PermissionData::ALLOW, $user->getGroup()->getPermissions()->getPermissionValue('parts_stock', 'reserve'));
    }

    public function testUpgradeSchemaToVersion6(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(5);
        $perm_data->setPermissionValue('parts', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('parts', 'edit', PermissionData::DISALLOW);

        $user = new TestPermissionHolder($perm_data);

        //The tag permissions are derived from the part permissions, as tags used to be edited with the part
        self::assertTrue($this->service->upgradeSchema($user, 6));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('tags', 'read'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('tags', 'edit'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('tags', 'create'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('tags', 'delete'));
        self::assertNull($user->getPermissions()->getPermissionValue('tags', 'show_history'));

        //Permissions which are already set are kept
        $perm_data->setSchemaVersion(5);
        $perm_data->setPermissionValue('tags', 'edit', PermissionData::ALLOW);
        self::assertTrue($this->service->upgradeSchema($user, 6));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('tags', 'edit'));
    }

    public function testUpgradeSchemaToVersion7(): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(6);
        $perm_data->setPermissionValue('parts', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('config', 'change_system_settings', PermissionData::DISALLOW);
        $user = new TestPermissionHolder($perm_data);

        //Who can see parts can save own views, who can change the system settings can share them
        self::assertTrue($this->service->upgradeSchema($user, 7));
        self::assertSame(PermissionData::ALLOW, $user->getPermissions()->getPermissionValue('custom_views', 'create'));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('custom_views', 'share'));

        //Permissions which are already set are kept
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(6);
        $perm_data->setPermissionValue('parts', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('custom_views', 'create', PermissionData::DISALLOW);
        $user = new TestPermissionHolder($perm_data);

        self::assertTrue($this->service->upgradeSchema($user, 7));
        self::assertSame(PermissionData::DISALLOW, $user->getPermissions()->getPermissionValue('custom_views', 'create'));
    }

    #[TestWith([PermissionData::INHERIT])]
    #[TestWith([PermissionData::DISALLOW])]
    public function testUpgradeSchemaToVersion8(?bool $parts_read): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(7);
        $perm_data->setPermissionValue('projects', 'read', PermissionData::ALLOW);
        $perm_data->setPermissionValue('parts', 'read', $parts_read);
        $user = new TestPermissionHolder($perm_data);

        self::assertTrue($this->service->upgradeSchema($user, 8));
        self::assertSame(PermissionData::ALLOW, $perm_data->getPermissionValue('parts', 'read'));
        self::assertSame(PermissionData::INHERIT, $perm_data->getPermissionValue('parts', 'edit'));

        //The result must be valid, so that nothing changes when the user is saved the next time
        self::assertFalse(self::getContainer()->get(PermissionManager::class)->ensureCorrectSetOperations($user));
    }

    #[TestWith([PermissionData::INHERIT])]
    #[TestWith([PermissionData::DISALLOW])]
    public function testUpgradeSchemaToVersion8DoesNotGrantPartsWithoutProjects(?bool $projects_read): void
    {
        $perm_data = new PermissionData();
        $perm_data->setSchemaVersion(7);
        $perm_data->setPermissionValue('projects', 'read', $projects_read);
        $perm_data->setPermissionValue('parts', 'read', PermissionData::DISALLOW);
        $user = new TestPermissionHolder($perm_data);

        self::assertTrue($this->service->upgradeSchema($user, 8));
        self::assertSame(PermissionData::DISALLOW, $perm_data->getPermissionValue('parts', 'read'));
        self::assertSame(PermissionData::INHERIT, $perm_data->getPermissionValue('categories', 'read'));
    }
}
