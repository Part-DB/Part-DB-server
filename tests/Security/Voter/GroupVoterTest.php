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

use App\Entity\UserSystem\Group;
use App\Security\Voter\GroupVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authorization\AccessDecision;

#[CoversClass(GroupVoter::class)]
final class GroupVoterTest extends AbstractVoterTestCase
{
    public function testRevertNeedsEditPermissionsPermission(): void
    {
        $this->loginAs($this->createUser(100, ['groups' => ['revert_element']]));
        $this->assertDenied('revert_element', Group::class);

        $this->loginAs($this->createUser(100, ['groups' => ['revert_element', 'edit_permissions']]));
        $this->assertGranted('revert_element', Group::class);
    }

    public function testDeniedRevertExplainsAllMissingPermissions(): void
    {
        $decision = new AccessDecision();
        $this->loginAs($this->createUser(100, ['groups' => ['revert_element']]));
        self::assertFalse(self::getContainer()->get(Security::class)->isGranted('revert_element', Group::class, $decision));
        self::assertStringContainsString('(groups.edit_permissions)', $decision->getMessage());
        self::assertStringContainsString('Reverting a group requires', $decision->getMessage());
        self::assertStringNotContainsString('(groups.revert_element)', $decision->getMessage());

        $decision = new AccessDecision();
        $this->loginAs($this->createUser(100));
        self::assertFalse(self::getContainer()->get(Security::class)->isGranted('revert_element', Group::class, $decision));
        self::assertStringContainsString('(groups.edit_permissions)', $decision->getMessage());
        self::assertStringContainsString('(groups.revert_element)', $decision->getMessage());
    }
}
