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
namespace App\Services\UserSystem;

use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\PermissionData;
use App\Entity\UserSystem\User;
use App\Helpers\TrinaryLogicHelper;
use App\Security\Interfaces\HasPermissionsInterface;

/**
 * @see \App\Tests\Services\UserSystem\PermissionSchemaUpdaterTest
 */
class PermissionSchemaUpdater
{
    /**
     * Check if the given user/group needs an update of its permission schema.
     * @return bool True if the permission schema needs an update, false otherwise.
     */
    public function isSchemaUpdateNeeded(HasPermissionsInterface $holder): bool
    {
        $perm_data = $holder->getPermissions();

        return $perm_data->getSchemaVersion() < PermissionData::CURRENT_SCHEMA_VERSION;
    }

    /**
     * Check if the given user, its group or any parent of the group needs an update of its permission schema.
     */
    public function isSchemaUpdateNeededRecursively(User $user): bool
    {
        if ($this->isSchemaUpdateNeeded($user)) {
            return true;
        }

        for ($group = $user->getGroup(); $group instanceof Group; $group = $group->getParent()) {
            if ($this->isSchemaUpdateNeeded($group)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Upgrades the permission schema of the given user/group to the chosen version.
     * Please note that this function does not flush the changes to DB!
     * @return bool True, if an upgrade was done, false if it was not needed.
     */
    public function upgradeSchema(HasPermissionsInterface $holder, int $target_version = PermissionData::CURRENT_SCHEMA_VERSION): bool
    {
        $e = null;
        if ($target_version > PermissionData::CURRENT_SCHEMA_VERSION) {
            throw new \InvalidArgumentException('The target version is higher than the maximum possible schema version!');
        }

        //Check if we need to do an update, if not, return false
        if ($target_version <= $holder->getPermissions()->getSchemaVersion()) {
            return false;
        }

        //Do the update
        for ($n = $holder->getPermissions()->getSchemaVersion(); $n < $target_version; ++$n) {
            $reflectionClass = new \ReflectionClass(self::class);
            try {
                $method = $reflectionClass->getMethod('upgradeSchemaToVersion'.($n + 1));
                $method->invoke($this, $holder);
            } catch (\ReflectionException $e) {
                throw new \RuntimeException('Could not find update method for schema version '.($n + 1), $e->getCode(), $e);
            }

            //Bump the schema version
            $holder->getPermissions()->setSchemaVersion($n + 1);
        }

        //When we end up here, we have done an upgrade and we can return true
        return true;
    }

    /**
     * Upgrades the permission schema of the given group and all of its parent groups to the chosen version.
     * Please note that this function does not flush the changes to DB!
     * @return bool True if an upgrade was done, false if it was not needed.
     */
    public function groupUpgradeSchemaRecursively(Group $group, int $target_version = PermissionData::CURRENT_SCHEMA_VERSION): bool
    {
        $updated = $this->upgradeSchema($group, $target_version);

        /** @var Group $parent */
        $parent = $group->getParent();
        while ($parent) {
            $updated = $this->upgradeSchema($parent, $target_version) || $updated;
            $parent = $parent->getParent();
        }

        return $updated;
    }

    /**
     * Upgrades the permissions schema of the given users and its parent (including parent groups) to the chosen version.
     * Please note that this function does not flush the changes to DB!
     * @return bool True if an upgrade was done, false if it was not needed.
     */
    public function userUpgradeSchemaRecursively(User $user, int $target_version = PermissionData::CURRENT_SCHEMA_VERSION): bool
    {
        $updated = $this->upgradeSchema($user, $target_version);
        if ($user->getGroup() instanceof Group) {
            $updated = $this->groupUpgradeSchemaRecursively($user->getGroup(), $target_version) || $updated;
        }

        return $updated;
    }

    private function upgradeSchemaToVersion1(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        //Use the part edit permission to set the preset value for the new part stock permission
        if (
            !$holder->getPermissions()->isPermissionSet('parts_stock', 'withdraw')
            && !$holder->getPermissions()->isPermissionSet('parts_stock', 'add')
            && !$holder->getPermissions()->isPermissionSet('parts_stock', 'move')
        ) { //Only do migration if the permission was not set already

            $new_value = $holder->getPermissions()->getPermissionValue('parts', 'edit');

            $holder->getPermissions()->setPermissionValue('parts_stock', 'withdraw', $new_value);
            $holder->getPermissions()->setPermissionValue('parts_stock', 'add', $new_value);
            $holder->getPermissions()->setPermissionValue('parts_stock', 'move', $new_value);
        }
    }

    private function upgradeSchemaToVersion2(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        //If the projects permissions are not defined yet, rename devices permission to projects (just copy its data over)
        if (!$holder->getPermissions()->isAnyOperationOfPermissionSet('projects')) {
            $operations_value = $holder->getPermissions()->getAllDefinedOperationsOfPermission('devices');
            $holder->getPermissions()->setAllOperationsOfPermission('projects', $operations_value);
            $holder->getPermissions()->removePermission('devices');
        }
    }

    private function upgradeSchemaToVersion3(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        $permissions = $holder->getPermissions();

        //If the system.show_updates permission is not defined yet, set it to true, if the user can view server info, server logs or edit users or groups
        if (!$permissions->isPermissionSet('system', 'show_updates')) {

            $new_value = TrinaryLogicHelper::or(
                $permissions->getPermissionValue('system', 'server_infos'),
                $permissions->getPermissionValue('system', 'show_logs'),
                $permissions->getPermissionValue('users', 'edit'),
                $permissions->getPermissionValue('groups', 'edit')
            );

            $permissions->setPermissionValue('system', 'show_updates', $new_value);
        }
    }

    private function upgradeSchemaToVersion4(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        $permissions = $holder->getPermissions();

        //If the reports.generate permission is not defined yet, set it to the value of reports.read
        if (!$permissions->isPermissionSet('parts_stock', 'stocktake')) {
            //Set the new permission to true only if both add and withdraw are allowed
            $new_value = TrinaryLogicHelper::and(
                $permissions->getPermissionValue('parts_stock', 'withdraw'),
                $permissions->getPermissionValue('parts_stock', 'add')
            );

            $permissions->setPermissionValue('parts_stock', 'stocktake', $new_value);
        }
    }

    private function upgradeSchemaToVersion5(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        $permissions = $holder->getPermissions();

        //Reserving stock takes it away from everyone else, just like withdrawing it, and the reserved stock is withdrawn
        //when the plan is built. So reserving (and releasing) stock is allowed, if withdrawing stock is allowed. The
        //value is copied as it is: if withdrawing is inherited from the group, reserving is inherited from it too, which
        //gives the same result, as the group is upgraded the same way.
        $stock_value = $permissions->getPermissionValue('parts_stock', 'withdraw');

        foreach (['reserve', 'release'] as $operation) {
            if (!$permissions->isPermissionSet('parts_stock', $operation)) {
                $permissions->setPermissionValue('parts_stock', $operation, $stock_value);
            }
        }

        //Planned builds are as sensitive as projects, so copy the defined values (allow and deny) of the projects
        //permission. Values that are not defined stay unset, so they are still inherited.
        if (!$permissions->isAnyOperationOfPermissionSet('planned_builds')) {
            foreach (['read', 'edit', 'create', 'delete', 'show_history'] as $operation) {
                $permissions->setPermissionValue('planned_builds', $operation, $permissions->getPermissionValue('projects', $operation));
            }
        }
    }

    private function upgradeSchemaToVersion6(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        $permissions = $holder->getPermissions();

        //Tags used to be a text field of the parts, so everybody who could edit parts could create, change and remove
        //tags. Derive the permissions of the new tag entities from the part permissions, so this does not change.
        if (!$permissions->isAnyOperationOfPermissionSet('tags')) {
            $permissions->setPermissionValue('tags', 'read', $permissions->getPermissionValue('parts', 'read'));
            $permissions->setPermissionValue('tags', 'edit', $permissions->getPermissionValue('parts', 'edit'));
            $permissions->setPermissionValue('tags', 'create', $permissions->getPermissionValue('parts', 'edit'));
            $permissions->setPermissionValue('tags', 'delete', $permissions->getPermissionValue('parts', 'edit'));
            $permissions->setPermissionValue('tags', 'show_history', $permissions->getPermissionValue('parts', 'show_history'));
            $permissions->setPermissionValue('tags', 'revert_element', $permissions->getPermissionValue('parts', 'revert_element'));
            $permissions->setPermissionValue('tags', 'import', $permissions->getPermissionValue('parts', 'import'));
        }
    }

    private function upgradeSchemaToVersion7(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        $permissions = $holder->getPermissions();

        //Everybody who can see parts can save their own custom views of the part lists. Sharing views with all users
        //is left to the ones who can change the system settings, which are shown to all users too (e.g. the banner).
        if (!$permissions->isAnyOperationOfPermissionSet('custom_views')) {
            $permissions->setPermissionValue('custom_views', 'create', $permissions->getPermissionValue('parts', 'read'));
            $permissions->setPermissionValue('custom_views', 'share', $permissions->getPermissionValue('config', 'change_system_settings'));
        }
    }

    private function upgradeSchemaToVersion8(HasPermissionsInterface $holder): void //@phpstan-ignore-line This is called via reflection
    {
        $permissions = $holder->getPermissions();

        //Reading projects requires reading parts now. Apply the same change, which saving the user/group would do (via
        //alsoSet): parts.read and everything it requires is allowed, even if it was denied before.
        if ($permissions->getPermissionValue('projects', 'read') !== PermissionData::ALLOW
            || $permissions->getPermissionValue('parts', 'read') === PermissionData::ALLOW) {
            return;
        }

        foreach (['parts', 'storelocations', 'footprints', 'categories', 'suppliers', 'manufacturers', 'currencies',
            'attachment_types', 'measurement_units', 'part_custom_states', 'tags'] as $permission) {
            $permissions->setPermissionValue($permission, 'read', PermissionData::ALLOW);
        }
    }
}
