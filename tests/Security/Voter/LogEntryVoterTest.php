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

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Entity\UserSystem\User;
use App\Security\Voter\LogEntryVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(LogEntryVoter::class)]
final class LogEntryVoterTest extends AbstractVoterTestCase
{
    private function createLogEntry(?User $user = null, LogTargetType $targetType = LogTargetType::NONE): AbstractLogEntry
    {
        $entry = new UserLoginLogEntry('127.0.0.1');
        if ($user !== null) {
            $entry->setUser($user);
        }
        (new \ReflectionProperty(AbstractLogEntry::class, 'target_type'))->setValue($entry, $targetType);

        return $entry;
    }

    public function testReadNeedsSystemShowLogs(): void
    {
        $entry = $this->createLogEntry($this->createUser(200, name: 'other_user'));

        $this->loginAs($this->createUser(100, ['self' => ['show_logs']]));
        $this->assertDenied('read', $entry);

        $this->loginAs($this->createUser(100, ['system' => ['show_logs']]));
        $this->assertGranted('read', $entry);
    }

    public function testOwnLogEntriesCanBeReadWithSelfPermission(): void
    {
        $user = $this->createUser(100, ['self' => ['show_logs']]);
        $entry = $this->createLogEntry($user);

        $this->loginAs($user);
        $this->assertGranted('read', $entry);

        //Without the self permission, the own log entries can not be read
        $user = $this->createUser(100);
        $this->loginAs($user);
        $this->assertDenied('read', $this->createLogEntry($user));
    }

    public function testDeleteNeedsSystemDeleteLogs(): void
    {
        $user = $this->createUser(100, ['system' => ['show_logs'], 'self' => ['show_logs']]);
        $entry = $this->createLogEntry($user);

        $this->loginAs($user);
        $this->assertDenied('delete', $entry);

        $this->loginAs($this->createUser(100, ['system' => ['delete_logs']]));
        $this->assertGranted('delete', $entry);
    }

    public function testShowDetailsWithoutTargetBehavesLikeRead(): void
    {
        $entry = $this->createLogEntry($this->createUser(200, name: 'other_user'));

        $this->loginAs($this->createUser(100, ['parts' => true]));
        $this->assertDenied('show_details', $entry);

        $this->loginAs($this->createUser(100, ['system' => ['show_logs']]));
        $this->assertGranted('show_details', $entry);
    }

    public function testShowDetailsWithTargetNeedsHistoryPermission(): void
    {
        $entry = $this->createLogEntry(targetType: LogTargetType::CATEGORY);

        //show_logs is not enough, the user must be allowed to view the history of the target type
        $this->loginAs($this->createUser(100, ['system' => ['show_logs'], 'parts' => true]));
        $this->assertDenied('show_details', $entry);

        $this->loginAs($this->createUser(100, ['categories' => ['show_history']]));
        $this->assertGranted('show_details', $entry);
    }

    public static function targetTypeProvider(): \Iterator
    {
        foreach (LogTargetType::cases() as $case) {
            if ($case === LogTargetType::NONE) {
                continue;
            }
            yield $case->name => [$case];
        }
    }

    /**
     * Ensures that the show_details check does not throw for any target type a log entry can have.
     */
    #[DataProvider('targetTypeProvider')]
    public function testShowDetailsWorksForAllTargetTypes(LogTargetType $targetType): void
    {
        $entry = $this->createLogEntry(targetType: $targetType);

        $this->loginAs($this->createUser(100));
        $this->assertDenied('show_details', $entry);

        $admin = $this->createUser(100);
        $this->permissionManager->setAllPermissions($admin, true);
        $this->loginAs($admin);
        $this->assertGranted('show_details', $entry);
    }

    public static function targetWithoutHistoryPermissionProvider(): \Iterator
    {
        yield [LogTargetType::BULK_INFO_PROVIDER_IMPORT_JOB];
        yield [LogTargetType::BULK_INFO_PROVIDER_IMPORT_JOB_PART];
        yield [LogTargetType::CUSTOM_VIEW];
    }

    #[DataProvider('targetWithoutHistoryPermissionProvider')]
    public function testShowDetailsForTargetsWithoutHistoryPermissionBehavesLikeRead(LogTargetType $targetType): void
    {
        $other = $this->createUser(200, name: 'other_user');

        $this->loginAs($this->createUser(100, ['system' => ['show_logs']]));
        $this->assertGranted('show_details', $this->createLogEntry($other, $targetType));

        $user = $this->createUser(100, ['self' => ['show_logs']]);
        $this->loginAs($user);
        $this->assertGranted('show_details', $this->createLogEntry($user, $targetType));
        $this->assertDenied('show_details', $this->createLogEntry($other, $targetType));
    }

    public function testUnsupportedAttributeIsDenied(): void
    {
        $admin = $this->createUser(100);
        $this->permissionManager->setAllPermissions($admin, true);
        $this->loginAs($admin);

        $this->assertDenied('edit', $this->createLogEntry());
    }
}
