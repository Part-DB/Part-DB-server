<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2020 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace App\Tests\Services\LabelSystem\BarcodeScanner;

use App\Entity\Parts\Manufacturer;
use App\Services\LabelSystem\BarcodeScanner\TMEBarcodeScanResult;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\Parts\Supplier;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Services\LabelSystem\BarcodeScanner\BarcodeScanResultHandler;
use App\Services\LabelSystem\BarcodeScanner\GTINBarcodeScanResult;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Services\LabelSystem\BarcodeScanner\BarcodeSourceType;
use App\Services\LabelSystem\BarcodeScanner\LocalBarcodeScanResult;
use Doctrine\ORM\EntityNotFoundException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use App\Services\LabelSystem\BarcodeScanner\EIGP114BarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\LCSCBarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\BarcodeScanResultInterface;
use InvalidArgumentException;


final class BarcodeScanResultHandlerTest extends KernelTestCase
{
    private ?BarcodeScanResultHandler $service = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(BarcodeScanResultHandler::class);
    }

    public static function urlDataProvider(): \Iterator
    {
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 1, BarcodeSourceType::INTERNAL), '/en/part/1'];
        //Part lot redirects to Part info page (Part lot 1 is associated with part 3)
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 1, BarcodeSourceType::INTERNAL), '/en/part/3?highlightLot=1'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 1, BarcodeSourceType::INTERNAL), '/en/store_location/1/parts'];
    }

    #[DataProvider('urlDataProvider')]
    #[Group('DB')]
    public function testGetRedirectURL(LocalBarcodeScanResult $scanResult, string $url): void
    {
        $this->assertSame($url, $this->service->getInfoURL($scanResult));
    }

    public function testGetRedirectEntityNotFound(): void
    {
        //If we encounter an invalid lot, we must get an null result
        $url = $this->service->getInfoURL(new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT,
            12_345_678, BarcodeSourceType::INTERNAL));

        $this->assertNull($url);
    }

    public function testGetRedirectURLReturnsNullOnUnknownScanType(): void
    {
        $unknown = new class implements BarcodeScanResultInterface {
            public function getDecodedForInfoMode(): array
            {
                return [];
            }
        };

        $this->assertNull($this->service->getInfoURL($unknown));
    }

    public function testEIGPBarcodeResolvePartOrNullReturnsNullWhenNotFound(): void
    {
        $scan = new EIGP114BarcodeScanResult([]);

        $this->assertNull($this->service->resolvePart($scan));
        $this->assertNull($this->service->getInfoURL($scan));
    }

    public function testLCSCBarcodeResolvePartOrNullReturnsNullWhenNotFound(): void
    {
        $scan = new LCSCBarcodeScanResult(
            fields: ['pc' => 'C0000000', 'pm' => 'NON_EXISTENT_MPN_12345'],
            rawInput: '{pc:C0000000,pm:NON_EXISTENT_MPN_12345}'
        );

        $this->assertNull($this->service->resolvePart($scan));
        $this->assertNull($this->service->getInfoURL($scan));
    }

    public function testResolveEntityReturnNullOnUnknownScanType(): void
    {
        $unknown = new class implements BarcodeScanResultInterface {
            public function getDecodedForInfoMode(): array
            {
                return [];
            }
        };

        $this->assertNull($this->service->resolvePart($unknown));
    }

    public function testResolveEntity(): void
    {
        $scan = new LocalBarcodeScanResult(LabelSupportedElement::PART, 1, BarcodeSourceType::INTERNAL);
        $part = $this->service->resolveEntity($scan);

        $this->assertSame(1, $part->getId());
        $this->assertInstanceOf(Part::class, $part);

        $scan = new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 1, BarcodeSourceType::INTERNAL);
        $entity = $this->service->resolveEntity($scan);
        $this->assertSame(1, $entity->getId());
        $this->assertInstanceOf(PartLot::class, $entity);

        $scan = new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 1, BarcodeSourceType::INTERNAL);
        $entity = $this->service->resolveEntity($scan);
        $this->assertSame(1, $entity->getId());
        $this->assertInstanceOf(StorageLocation::class, $entity);
    }

    public function testResolvePart(): void
    {
        $scan = new LocalBarcodeScanResult(LabelSupportedElement::PART, 1, BarcodeSourceType::INTERNAL);
        $part = $this->service->resolvePart($scan);

        $this->assertSame(1, $part->getId());

        $scan = new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 1, BarcodeSourceType::INTERNAL);
        $part = $this->service->resolvePart($scan);
        $this->assertSame(3, $part->getId());

        $scan = new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 1, BarcodeSourceType::INTERNAL);
        $part = $this->service->resolvePart($scan);
        $this->assertNull($part); //Store location does not resolve to a part
    }

    public function testGetCreateInfos(): void
    {
        $lcscScan = LCSCBarcodeScanResult::parse('{pbn:PB1,on:ON1,pc:C138033,pm:RC0402FR-071ML,qty:10}');
        $infos = $this->service->getCreateInfos($lcscScan);

        $this->assertSame('lcsc', $infos['providerKey']);
        $this->assertSame('C138033', $infos['providerId']);
    }

    #[Group('DB')]
    public function testResolveGTINInEquivalentForms(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $part = $em->find(Part::class, 1);
        $part->setGtin('123456789012');
        $em->flush();

        foreach (['123456789012', '0123456789012', '00123456789012'] as $gtin) {
            $this->assertSame($part, $this->service->resolveEntity(new GTINBarcodeScanResult($gtin)));
        }
        $this->assertNull($this->service->resolveEntity(new GTINBarcodeScanResult('4006381333900')));

        //An exact match has precedence over an equivalent form
        $exact = $em->find(Part::class, 2);
        $exact->setGtin('0123456789012');
        $em->flush();
        $this->assertSame($exact, $this->service->resolveEntity(new GTINBarcodeScanResult('0123456789012')));
        $this->assertSame($part, $this->service->resolveEntity(new GTINBarcodeScanResult('123456789012')));
    }

    public function testFirstPartIsUsedIfMultipleMatch(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $category = $em->getRepository(Category::class)->findOneBy([]);
        $supplier = $em->getRepository(Supplier::class)->findOneBy([]);
        foreach (['Duplicate 1', 'Duplicate 2'] as $name) {
            $part = new Part();
            $part->setName($name);
            $part->setCategory($category);
            $part->setManufacturerProductNumber('DUPLICATE-MPN');
            $orderdetail = new Orderdetail();
            $orderdetail->setSupplier($supplier);
            $orderdetail->setSupplierpartnr('C99887766');
            $part->addOrderdetail($orderdetail);
            $em->persist($part);
            //Ensure the order of the IDs
            $em->flush();
        }

        $vendor = new EIGP114BarcodeScanResult(['1P' => 'duplicate-mpn']);
        $this->assertSame('Duplicate 1', $this->service->resolvePart($vendor)?->getName());
        $lcsc = new LCSCBarcodeScanResult(['pc' => 'C99887766'], '{pc:C99887766}');
        $this->assertSame('Duplicate 1', $this->service->resolvePart($lcsc)?->getName());
    }

    public function testBarcodesWithoutPartNumber(): void
    {
        $lcsc = new LCSCBarcodeScanResult(['on' => 'ORDER', 'qty' => '5'], '{on:ORDER,qty:5}');
        $this->assertNull($this->service->resolveEntity($lcsc));
        $this->assertNull($this->service->getCreateInfos($lcsc));

        $tme = TMEBarcodeScanResult::parse('https://www.tme.eu/details/DOES-NOT-EXIST-1');
        $this->assertNull($this->service->resolveEntity($tme));
    }

    private function createPart(string $name, string $mpn, ?Manufacturer $manufacturer = null): Part
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $part = (new Part())->setName($name)->setManufacturerProductNumber($mpn)->setManufacturer($manufacturer);
        $part->setCategory($em->getRepository(Category::class)->findOneBy([]));
        $em->persist($part);
        $em->flush();

        return $part;
    }

    public function testManufacturerNameOnLabelIsOnlyPreferred(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $mouser = new EIGP114BarcodeScanResult(['1P' => 'lm358-test', '1V' => 'Texas Instruments']);
        $tme = TMEBarcodeScanResult::parse('PN:X-1 MFR:TEXAS INSTRUMENTS MPN:LM358-TEST https://www.tme.eu/details/X-1');

        //No part of this manufacturer exists
        $other = $this->createPart('Other', 'LM358-TEST');
        $this->assertSame($other, $this->service->resolvePart($mouser));
        $this->assertSame($other, $this->service->resolvePart($tme));

        //The alternative names of the manufacturer are considered
        $manufacturer = (new Manufacturer())->setName('TI');
        $manufacturer->setAlternativeNames(['Texas Instruments']);
        $em->persist($manufacturer);
        $part = $this->createPart('TI', 'LM358-TEST', $manufacturer);
        $this->assertSame($part, $this->service->resolvePart($mouser));
        $this->assertSame($part, $this->service->resolvePart($tme));
    }

    public function testDigikeyPartNumberIsComparedWithSupplierPartNumbers(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $part = $this->createPart('Digikey', '');
        $orderdetail = (new Orderdetail())->setSupplierPartNr('296-TEST-1-ND');
        $orderdetail->setSupplier($em->getRepository(Supplier::class)->findOneBy([]));
        $part->addOrderdetail($orderdetail);
        $em->flush();

        $this->assertSame($part, $this->service->resolvePart(new EIGP114BarcodeScanResult(['1P' => 'UNKNOWN', '30P' => '296-TEST-1-ND'])));
    }
}
