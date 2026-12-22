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
use App\Entity\Parts\PartAssociation;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Security\Voter\BOMEntryVoter;
use App\Security\Voter\OrderdetailVoter;
use App\Security\Voter\PartAssociationVoter;
use App\Security\Voter\PricedetailVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the voters of entities, which belong to a part (or project) and derive their permissions from it.
 */
#[CoversClass(OrderdetailVoter::class)]
#[CoversClass(PricedetailVoter::class)]
#[CoversClass(PartAssociationVoter::class)]
#[CoversClass(BOMEntryVoter::class)]
final class PartSubEntityVotersTest extends AbstractVoterTestCase
{
    /**
     * Each entry is [subject attached to a part, the same type of subject without a part, class name]
     */
    public static function subjectProvider(): \Iterator
    {
        yield 'orderdetail' => [
            static function (): Orderdetail {
                $orderdetail = new Orderdetail();
                (new Part())->addOrderdetail($orderdetail);
                return $orderdetail;
            },
            static fn(): Orderdetail => new Orderdetail(),
            Orderdetail::class,
        ];

        yield 'pricedetail' => [
            static function (): Pricedetail {
                $orderdetail = new Orderdetail();
                (new Part())->addOrderdetail($orderdetail);
                $pricedetail = new Pricedetail();
                $orderdetail->addPricedetail($pricedetail);
                return $pricedetail;
            },
            static function (): Pricedetail {
                //Pricedetail with an orderdetail, which itself has no part
                $pricedetail = new Pricedetail();
                (new Orderdetail())->addPricedetail($pricedetail);
                return $pricedetail;
            },
            Pricedetail::class,
        ];

        yield 'part association' => [
            static function (): PartAssociation {
                $association = new PartAssociation();
                $association->setOwner(new Part());
                return $association;
            },
            static fn(): PartAssociation => new PartAssociation(),
            PartAssociation::class,
        ];
    }

    #[DataProvider('subjectProvider')]
    public function testReadAndEditDelegateToPart(\Closure $withPart, \Closure $withoutPart, string $class): void
    {
        $subject = $withPart();

        $this->loginAs($this->createUser(100, ['parts' => ['read']]));
        $this->assertGranted('read', $subject);
        $this->assertDenied('edit', $subject);

        $this->loginAs($this->createUser(100, ['parts' => ['read', 'edit']]));
        $this->assertGranted('edit', $subject);
        $this->assertDenied('show_history', $subject);

        $this->loginAs($this->createUser(100, ['parts' => ['show_history', 'revert_element']]));
        $this->assertGranted('show_history', $subject);
        $this->assertGranted('revert_element', $subject);
    }

    #[DataProvider('subjectProvider')]
    public function testIsDeniedWithoutPartPermission(\Closure $withPart, \Closure $withoutPart, string $class): void
    {
        $user = $this->createUser(100);
        $this->permissionManager->setAllPermissions($user, true);
        $this->permissionManager->setAllOperationsOfPermission($user, 'parts', false);
        $this->loginAs($user);

        foreach ([$withPart(), $withoutPart(), $class] as $subject) {
            $this->assertDenied('read', $subject);
            $this->assertDenied('edit', $subject);
            $this->assertDenied('delete', $subject);
        }
    }

    #[DataProvider('subjectProvider')]
    public function testWithoutPartUsesGenericPartPermission(\Closure $withPart, \Closure $withoutPart, string $class): void
    {
        $this->loginAs($this->createUser(100, ['parts' => ['read', 'edit']]));

        foreach ([$withoutPart(), $class] as $subject) {
            $this->assertGranted('read', $subject);
            //create and delete are mapped to the edit operation
            $this->assertGranted('edit', $subject);
            $this->assertGranted('create', $subject);
            $this->assertGranted('delete', $subject);
            $this->assertDenied('show_history', $subject);
        }

        $this->loginAs($this->createUser(100, ['parts' => ['read']]));
        foreach ([$withoutPart(), $class] as $subject) {
            $this->assertDenied('create', $subject);
        }
    }

    private function createBomEntryWithProject(): ProjectBOMEntry
    {
        $entry = new ProjectBOMEntry();
        (new Project())->addBomEntry($entry);

        return $entry;
    }

    public function testBomEntryDelegatesToProject(): void
    {
        $entry = $this->createBomEntryWithProject();

        $this->loginAs($this->createUser(100, ['projects' => ['read'], 'parts' => ['read']]));
        $this->assertGranted('read', $entry);
        $this->assertDenied('show_history', $entry);
        $this->assertDenied('edit', $entry);
        $this->assertDenied('create', $entry);
        $this->assertDenied('delete', $entry);

        //All modifications need edit permission on the project
        $this->loginAs($this->createUser(100, ['projects' => ['read', 'edit'], 'parts' => ['read']]));
        $this->assertGranted('edit', $entry);
        $this->assertGranted('create', $entry);
        $this->assertGranted('delete', $entry);

        $this->loginAs($this->createUser(100, ['projects' => ['show_history'], 'parts' => ['read']]));
        $this->assertGranted('show_history', $entry);
        $this->assertDenied('read', $entry);
    }

    public function testBomEntryIsDeniedWithoutProjectPermission(): void
    {
        $entry = $this->createBomEntryWithProject();
        $entry->setPart(new Part());

        $this->loginAs($this->createUser(100, ['parts' => true]));
        $this->assertDenied('read', $entry);
        $this->assertDenied('edit', $entry);
    }

    public function testBomEntryIsDeniedWithoutPartReadPermission(): void
    {
        $this->loginAs($this->createUser(100, ['projects' => true]));

        foreach ([$this->createBomEntryWithProject(), ProjectBOMEntry::class] as $subject) {
            foreach (['read', 'edit', 'create', 'delete', 'show_history'] as $attribute) {
                $this->assertDenied($attribute, $subject);
            }
        }
    }

    public function testBomEntryClassStringUsesProjectPermission(): void
    {
        $this->loginAs($this->createUser(100, ['projects' => ['read'], 'parts' => ['read']]));
        $this->assertGranted('read', ProjectBOMEntry::class);
        $this->assertDenied('edit', ProjectBOMEntry::class);

        $this->loginAs($this->createUser(100, ['projects' => ['read', 'edit'], 'parts' => ['read']]));
        $this->assertGranted('create', ProjectBOMEntry::class);
    }

    public function testBomEntryWithoutProjectIsAllowed(): void
    {
        //A BOM entry without a project can not be persisted (validation and DB constraint), so the voter allows
        //everything, as the project is not known yet during creation.
        $this->loginAs($this->createUser(100));
        $this->assertGranted('read', new ProjectBOMEntry());
        $this->assertGranted('create', new ProjectBOMEntry());
    }
}
