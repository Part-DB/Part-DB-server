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

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Security\Voter\PartLotVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

#[CoversClass(PartLotVoter::class)]
final class PartLotVoterTest extends AbstractVoterTestCase
{
    private function createLotWithPart(): PartLot
    {
        $part = new Part();
        $lot = new PartLot();
        $part->addPartLot($lot);

        return $lot;
    }

    public function testReadAndEditDelegateToPart(): void
    {
        $lot = $this->createLotWithPart();

        $this->loginAs($this->createUser(100, ['parts' => ['read']]));
        $this->assertGranted('read', $lot);
        $this->assertDenied('edit', $lot);

        $this->loginAs($this->createUser(100, ['parts' => ['read', 'edit']]));
        $this->assertGranted('edit', $lot);
    }

    public function testHistoryDelegatesToPart(): void
    {
        $lot = $this->createLotWithPart();

        $this->loginAs($this->createUser(100, ['parts' => ['show_history']]));
        $this->assertGranted('show_history', $lot);
        $this->assertDenied('revert_element', $lot);

        $this->loginAs($this->createUser(100, ['parts' => ['revert_element']]));
        $this->assertGranted('revert_element', $lot);
    }

    public function testLotWithoutPartUsesGenericPartPermission(): void
    {
        $lot = new PartLot();

        $this->loginAs($this->createUser(100, ['parts' => ['read', 'edit']]));
        $this->assertGranted('read', $lot);
        //create and delete are mapped to the edit operation
        $this->assertGranted('create', $lot);
        $this->assertGranted('delete', $lot);
        $this->assertDenied('show_history', $lot);

        $this->loginAs($this->createUser(100, ['parts' => ['read']]));
        $this->assertDenied('edit', $lot);
        $this->assertDenied('create', $lot);
    }

    public function testClassStringUsesGenericPartPermission(): void
    {
        $this->loginAs($this->createUser(100, ['parts' => ['read', 'edit']]));
        $this->assertGranted('read', PartLot::class);
        $this->assertGranted('create', PartLot::class);
        $this->assertDenied('show_history', PartLot::class);
    }

    public static function stockOperationProvider(): \Iterator
    {
        yield ['withdraw'];
        yield ['add'];
        yield ['move'];
        yield ['stocktake'];
    }

    #[DataProvider('stockOperationProvider')]
    public function testStockOperationsUsePartsStockPermission(string $operation): void
    {
        $lot = $this->createLotWithPart();

        $this->loginAs($this->createUser(100, ['parts_stock' => [$operation]]));
        $this->assertGranted($operation, $lot);
        $this->assertGranted($operation, PartLot::class);

        //Part edit permission alone is not enough
        $this->loginAs($this->createUser(100, ['parts' => true]));
        $this->assertDenied($operation, $lot);
    }

    #[DataProvider('stockOperationProvider')]
    public function testStockOperationsOnOwnedLotRequireOwner(string $operation): void
    {
        $owner = $this->createUser(100, ['parts_stock' => true]);
        $otherUser = $this->createUser(101, ['parts_stock' => true]);

        $lot = $this->createLotWithPart();
        $lot->setOwner($owner);

        $this->loginAs($owner);
        $this->assertGranted($operation, $lot);

        $this->loginAs($otherUser);
        $this->assertDenied($operation, $lot);
    }

    public function testOwnerIsMatchedById(): void
    {
        $owner = $this->createUser(100, ['parts_stock' => true]);
        //A different instance of the same user (e.g. a reloaded entity) must still be recognized as owner
        $sameUserOtherInstance = $this->createUser(100, ['parts_stock' => true]);

        $lot = $this->createLotWithPart();
        $lot->setOwner($owner);

        $this->loginAs($sameUserOtherInstance);
        $this->assertGranted('withdraw', $lot);
    }

    public function testOwnerStillNeedsStockPermission(): void
    {
        $owner = $this->createUser(100, ['parts_stock' => ['add']]);

        $lot = $this->createLotWithPart();
        $lot->setOwner($owner);

        $this->loginAs($owner);
        $this->assertGranted('add', $lot);
        $this->assertDenied('withdraw', $lot);
    }

    public function testDirectVoteWithoutVoteObjectOnForeignLot(): void
    {
        $lot = $this->createLotWithPart();
        $lot->setOwner($this->createUser(100, ['parts_stock' => true]));
        $otherUser = $this->createUser(101, ['parts_stock' => true]);

        //Calling the voter directly does not pass a Vote object, which must not cause an error when denying
        $voter = self::getContainer()->get(PartLotVoter::class);
        $token = new UsernamePasswordToken($otherUser, 'main', $otherUser->getRoles());
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $lot, ['withdraw']));
    }
}
