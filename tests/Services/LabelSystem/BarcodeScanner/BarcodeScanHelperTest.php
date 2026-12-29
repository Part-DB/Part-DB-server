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

use App\Services\LabelSystem\BarcodeScanner\AmazonBarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\GTINBarcodeScanResult;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Category;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Parts\Part;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Services\LabelSystem\BarcodeScanner\BarcodeScanHelper;
use App\Services\LabelSystem\BarcodeScanner\BarcodeScanResultInterface;
use App\Services\LabelSystem\BarcodeScanner\BarcodeSourceType;
use App\Services\LabelSystem\BarcodeScanner\EIGP114BarcodeScanResult;
use App\Services\LabelSystem\BarcodeScanner\LocalBarcodeScanResult;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Services\LabelSystem\BarcodeScanner\LCSCBarcodeScanResult;

final class BarcodeScanHelperTest extends WebTestCase
{
    private ?BarcodeScanHelper $service = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(BarcodeScanHelper::class);
    }

    public static function dataProvider(): \Iterator
    {
        //QR URL content:
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 1, BarcodeSourceType::INTERNAL),
            'https://localhost:8000/scan/lot/1'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 123, BarcodeSourceType::INTERNAL),
            'https://localhost:8000/scan/part/123'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 4, BarcodeSourceType::INTERNAL),
            'http://foo.bar/part-db/scan/location/4'];

        //Current Code39 format:
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 10, BarcodeSourceType::INTERNAL),
            'L0010'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 123, BarcodeSourceType::INTERNAL),
            'L0123'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 123456, BarcodeSourceType::INTERNAL),
            'L123456'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 2, BarcodeSourceType::INTERNAL),
            'P0002'];

        //Development phase Code39 barcodes:
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 10, BarcodeSourceType::INTERNAL),
            'L-000010'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 10, BarcodeSourceType::INTERNAL),
            'Lß000010'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 123, BarcodeSourceType::INTERNAL),
            'P-000123'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 123, BarcodeSourceType::INTERNAL),
            'S-000123'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 12_345_678, BarcodeSourceType::INTERNAL),
            'L-12345678'];

        //Legacy storelocation format
        yield [new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 336, BarcodeSourceType::INTERNAL),
            '$L00336'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::STORELOCATION, 12_345_678, BarcodeSourceType::INTERNAL),
            '$L12345678'];

        //Legacy Part format
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 123, BarcodeSourceType::INTERNAL),
            '0000123'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 123, BarcodeSourceType::INTERNAL),
            '00001236'];
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 1_234_567, BarcodeSourceType::INTERNAL),
            '12345678'];

        //Test IPN barcode
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART, 2, BarcodeSourceType::IPN),
            'IPN123'];

        //Test vendor barcode
        yield [new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 2,BarcodeSourceType::USER_DEFINED),
            'lot2_vendor_barcode'];


        $input =  "[)>\x1E06\x1DP596-777A1-ND\x1D1PXAF4444\x1DQ3\x1D10D1452\x1D1TBF1103\x1D4LUS\x1E\x04";
        $eigp114Result = new EIGP114BarcodeScanResult([
            'P' => '596-777A1-ND',
            '1P' => 'XAF4444',
            'Q' => '3',
            '10D' => '1452',
            '1T' => 'BF1103',
            '4L' => 'US',
        ], $input);

        yield [$eigp114Result, $input];

        $lcscInput = '{pc:C138033,pm:RC0402FR-071ML,qty:10}';
        $lcscResult = new LCSCBarcodeScanResult(
            ['pc' => 'C138033', 'pm' => 'RC0402FR-071ML', 'qty' => '10'],
            $lcscInput
        );

        yield [$lcscResult, $lcscInput];
    }

    public static function invalidDataProvider(): \Iterator
    {
        yield ['https://localhost/part/1'];
        //Without scan
        yield ['L-'];
        //Without number
        yield ['L-123'];
        //Too short
        yield ['X-123456'];
        //Unknown prefix
        yield ['XXXWADSDF sdf'];
        //Garbage
        yield [''];
    }

    #[DataProvider('dataProvider')]
    public function testNormalizeBarcodeContent(BarcodeScanResultInterface $expected, string $input): void
    {
        $this->assertEquals($expected, $this->service->scanBarcodeContent($input));
    }

    #[DataProvider('invalidDataProvider')]
    public function testInvalidFormats(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->scanBarcodeContent($input);
    }

    public function testAutoDetectLcscBarcode(): void
    {
        $input = '{pbn:PB1,on:ON1,pc:C138033,pm:RC0402FR-071ML,qty:10}';

        $result = $this->service->scanBarcodeContent($input);

        $this->assertInstanceOf(LCSCBarcodeScanResult::class, $result);
        $this->assertSame('C138033', $result->lcscCode);
        $this->assertSame('RC0402FR-071ML', $result->mpn);
    }

    public function testLcscExplicitTypeParses(): void
    {
        $input = '{pc:C138033,pm:RC0402FR-071ML,qty:10}';

        $result = $this->service->scanBarcodeContent($input, BarcodeSourceType::LCSC);

        $this->assertInstanceOf(LCSCBarcodeScanResult::class, $result);
        $this->assertSame('C138033', $result->lcscCode);
        $this->assertSame('RC0402FR-071ML', $result->mpn);
    }

    public function testLcscExplicitTypeRejectsNonLcsc(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->scanBarcodeContent('not-an-lcsc', BarcodeSourceType::LCSC);
    }

    public function testIPNLookingLikeAnInternalBarcodeIsFound(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $part = $entityManager->getRepository(Part::class)->findOneBy([]);
        $this->assertInstanceOf(Part::class, $part);
        $old_ipn = $part->getIpn();

        try {
            foreach (['C1234', 'C-123456'] as $ipn) {
                $part->setIpn($ipn);
                $entityManager->flush();

                $result = $this->service->scanBarcodeContent($ipn);
                $this->assertInstanceOf(LocalBarcodeScanResult::class, $result);
                $this->assertSame($part->getID(), $result->target_id);
                $this->assertSame(BarcodeSourceType::IPN, $result->source_type);
            }
        } finally {
            $part->setIpn($old_ipn);
            $entityManager->flush();
        }
    }

    public function testUnknownPrefixesAndTypesAreRejected(): void
    {
        foreach (['X1234', 'https://example.com/scan/unknown/1'] as $input) {
            try {
                $this->service->scanBarcodeContent($input, BarcodeSourceType::INTERNAL);
                $this->fail('The barcode should have been rejected: '.$input);
            } catch (\InvalidArgumentException $exception) {
                $this->assertSame('Could not parse barcode', $exception->getMessage());
            }
        }
    }

    private function createPart(string $name): Part
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $part = new Part();
        $part->setName($name);
        $part->setCategory($entityManager->getRepository(Category::class)->findOneBy([]));
        $entityManager->persist($part);

        return $part;
    }

    public function testExistingElementsArePreferredToInternalIDs(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $ipnPart1 = $this->createPart('IPN 1')->setIpn('1234567');
        $ipnPart2 = $this->createPart('IPN 2')->setIpn('P1234');
        $this->createPart('GTIN')->setGtin('96385074');
        $lot = (new PartLot())->setUserBarcode('7654321');
        $ipnPart1->addPartLot($lot);
        $entityManager->flush();

        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART, $ipnPart1->getID(), BarcodeSourceType::IPN),
            $this->service->scanBarcodeContent('1234567'));
        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART, $ipnPart2->getID(), BarcodeSourceType::IPN),
            $this->service->scanBarcodeContent('P1234'));
        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, $lot->getID(), BarcodeSourceType::USER_DEFINED),
            $this->service->scanBarcodeContent('7654321'));
        $this->assertInstanceOf(GTINBarcodeScanResult::class, $this->service->scanBarcodeContent('96385074'));

        //If the internal format is explicitly chosen, it is always used
        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART, 1234, BarcodeSourceType::INTERNAL),
            $this->service->scanBarcodeContent('P1234', BarcodeSourceType::INTERNAL));
    }

    public function testSurroundingWhitespaceIsIgnored(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $lot = (new PartLot())->setUserBarcode(' exact ');
        $this->createPart('Whitespace')->addPartLot($lot);
        $entityManager->flush();

        $ipn = new LocalBarcodeScanResult(LabelSupportedElement::PART, 2, BarcodeSourceType::IPN);
        $this->assertEquals($ipn, $this->service->scanBarcodeContent(" IPN123\r\n"));
        $this->assertEquals($ipn, $this->service->scanBarcodeContent('IPN123 ', BarcodeSourceType::IPN));
        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, 2, BarcodeSourceType::USER_DEFINED),
            $this->service->scanBarcodeContent("lot2_vendor_barcode\n"));
        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART_LOT, $lot->getID(), BarcodeSourceType::USER_DEFINED),
            $this->service->scanBarcodeContent(' exact '));
        $this->assertEquals(new GTINBarcodeScanResult('4006381333931'), $this->service->scanBarcodeContent("4006381333931\r"));
        $this->assertEquals(new AmazonBarcodeScanResult('B07XJ8C8F5'), $this->service->scanBarcodeContent('B07XJ8C8F5 '));
    }

    public function testGTIN8IsOnlyAnInternalIDIfThePartExists(): void
    {
        $this->assertEquals(new GTINBarcodeScanResult('40123455'), $this->service->scanBarcodeContent('40123455'));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $part = $this->createPart('Large ID');
        $entityManager->flush();
        $entityManager->getRepository(Part::class)->changeID($part, 4_012_345);

        $this->assertEquals(new LocalBarcodeScanResult(LabelSupportedElement::PART, 4_012_345, BarcodeSourceType::INTERNAL),
            $this->service->scanBarcodeContent('40123455'));
    }
}
