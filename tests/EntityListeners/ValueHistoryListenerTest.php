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

namespace App\Tests\EntityListeners;

use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\PartValueHistoryEntry;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Repository\PartValueHistoryRepository;
use App\Services\ValueHistory\ValueHistoryMetric;
use App\Settings\BehaviorSettings\ValueHistorySettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ValueHistoryListenerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private PartValueHistoryRepository $repository;
    private ValueHistorySettings $settings;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = $this->em->getRepository(PartValueHistoryEntry::class);
        $this->settings = self::getContainer()->get(ValueHistorySettings::class);
        $this->settings->enabled = true;
        $this->settings->metrics = ValueHistoryMetric::cases();
        $this->settings->parameters = 'Listener: *';
    }

    public function testANewPartIsRecorded(): void
    {
        $part = $this->createPart();
        $lot = new PartLot();
        $lot->setAmount(3.0);
        $part->addPartLot($lot);
        $this->em->flush();

        $this->assertSame(['instock' => [3.0]], $this->values($part));
    }

    public function testChangesOfTheLotsAreRecorded(): void
    {
        $part = $this->createPart();
        $lot = new PartLot();
        $lot->setAmount(3.0);
        $part->addPartLot($lot);
        $this->em->flush();

        //Only the lot changes, not the part itself
        $lot->setAmount(4.0);
        $this->em->flush();

        $this->assertSame(['instock' => [4.0]], $this->values($part));
    }

    public function testALotMovedToAnotherPartIsRecordedForBothParts(): void
    {
        $part = $this->createPart();
        $other = $this->createPart();
        foreach ([$part, $part, $other] as $index => $owner) {
            $lot = new PartLot();
            $lot->setAmount(3.0 + $index);
            $owner->addPartLot($lot);
        }
        $this->em->flush();
        $this->assertSame(['instock' => [7.0]], $this->values($part));
        $this->assertSame(['instock' => [5.0]], $this->values($other));

        $part->getPartLots()->first()->setPart($other);
        $this->em->flush();

        $this->assertSame(['instock' => [4.0]], $this->values($part));
        $this->assertSame(['instock' => [8.0]], $this->values($other));
    }

    public function testRetrievalsOfTheSuppliersAreRecorded(): void
    {
        $part = $this->createPart();
        $supplier = new Supplier();
        $supplier->setName('Listener supplier');
        $this->em->persist($supplier);
        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($supplier);
        $orderdetail->setAvailability(1000.0, 21, new \DateTimeImmutable('-1 day'));
        $part->addOrderdetail($orderdetail);
        $this->em->flush();

        $orderdetail->setAvailability(900.0, 21);
        $this->em->flush();

        $this->assertSame(['supplier_lead_time' => [21.0, 21.0], 'supplier_stock' => [1000.0, 900.0]], $this->values($part));
    }

    public function testChangedAndRemovedParametersAreRecorded(): void
    {
        $part = $this->createPart();
        $parameter = new PartParameter();
        $parameter->setName('Listener: Stock');
        $parameter->setValueText('100');
        $part->addParameter($parameter);
        $this->em->flush();

        $parameter->setValueText('80');
        $this->em->flush();
        //The changes of a day replace each other
        $this->assertSame(['parameter' => [80.0]], $this->values($part));

        $part->removeParameter($parameter);
        $this->em->flush();
        $this->assertSame(['parameter' => [null]], $this->values($part));
    }

    public function testNothingIsRecordedIfDisabled(): void
    {
        $this->settings->enabled = false;
        $part = $this->createPart();
        $lot = new PartLot();
        $lot->setAmount(3.0);
        $part->addPartLot($lot);
        $this->em->flush();

        $this->assertFalse($this->repository->hasHistory($part));
    }

    public function testTheHistoryIsDeletedWithThePart(): void
    {
        $part = $this->createPart();
        $lot = new PartLot();
        $lot->setAmount(3.0);
        $part->addPartLot($lot);
        $this->em->flush();
        $id = $part->getID();

        $this->em->remove($part);
        $this->em->flush();

        $this->assertSame(0, $this->repository->count(['part' => $id]));
    }

    /**
     * @return array<string, list<?float>>
     */
    private function values(Part $part): array
    {
        $values = [];
        foreach ($this->repository->findForPart($part) as $entry) {
            $values[$entry->getMetric()->value][] = $entry->getValue();
        }
        ksort($values);

        return $values;
    }

    private function createPart(): Part
    {
        $part = new Part();
        $part->setName('Listener test part');
        $part->setCategory($this->em->find(Category::class, 1));
        $this->em->persist($part);

        return $part;
    }
}
