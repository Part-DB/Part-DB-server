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
namespace App\Tests\Services\InfoProviderSystem;

use App\Entity\PriceInformations\Currency;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Parts\ManufacturingStatus;
use App\Services\InfoProviderSystem\DTOs\FileDTO;
use App\Services\InfoProviderSystem\DTOs\ParameterDTO;
use App\Services\InfoProviderSystem\DTOs\PartDetailDTO;
use App\Services\InfoProviderSystem\DTOs\PriceDTO;
use App\Services\InfoProviderSystem\DTOs\PurchaseInfoDTO;
use App\Services\InfoProviderSystem\DTOtoEntityConverter;
use PhpParser\Node\Param;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DTOtoEntityConverterTest extends WebTestCase
{

    private ?DTOtoEntityConverter $service = null;

    public function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(DTOtoEntityConverter::class);
    }

    public function testConvertParameter(): void
    {
        $dto = new ParameterDTO(
            name: 'TestParameter',
            value_text: 'Text',
            value_typ: 10.0, value_min: 0.0, value_max: 100.0,
            unit: 'kg', symbol: 'TP', group: 'TestGroup'
        );

        $entity = $this->service->convertParameter($dto);

        $this->assertSame($dto->name, $entity->getName());
        $this->assertEquals($dto->value_text, $entity->getValueText());
        $this->assertEquals($dto->value_typ, $entity->getValueTypical());
        $this->assertEquals($dto->value_min, $entity->getValueMin());
        $this->assertEquals($dto->value_max, $entity->getValueMax());
        $this->assertEquals($dto->unit, $entity->getUnit());
        $this->assertEquals($dto->symbol, $entity->getSymbol());
        $this->assertEquals($dto->group, $entity->getGroup());
    }

    public function testConvertPriceOtherCurrency(): void
    {
        $dto = new PriceDTO(
            minimum_discount_amount: 5,
            price: "10.0",
            currency_iso_code: 'CNY',
            includes_tax: true,
            price_related_quantity: 10.0,
        );

        $entity = $this->service->convertPrice($dto);
        $this->assertSame($dto->minimum_discount_amount, $entity->getMinDiscountQuantity());
        $this->assertSame((float) $dto->price, (float) (string) $entity->getPrice());
        $this->assertEquals($dto->price_related_quantity, $entity->getPriceRelatedQuantity());

        //For non-base currencies, a new currency entity is created
        $currency = $entity->getCurrency();
        $this->assertInstanceOf(Currency::class, $currency);
        $this->assertEquals($dto->currency_iso_code, $currency->getIsoCode());
    }

    public function testConvertPriceBaseCurrency(): void
    {
        $dto = new PriceDTO(
            minimum_discount_amount: 5,
            price: "10.0",
            currency_iso_code: 'EUR',
        );

        $entity = $this->service->convertPrice($dto);

        //For base currencies, the currency field is null
        $this->assertNull($entity->getCurrency());
    }

    public function testConvertPurchaseInfo(): void
    {
        $prices = [
            new PriceDTO(1, "10.0", 'EUR'),
            new PriceDTO(5, "9.0", 'EUR'),
        ];

        $dto = new PurchaseInfoDTO(
            distributor_name: 'TestDistributor',
            order_number: 'TestOrderNumber',
            prices: $prices,
            product_url: 'https://example.com',
            prices_include_vat: true,
            available_amount: 1234.0,
        );

        $entity = $this->service->convertPurchaseInfo($dto);

        $this->assertSame($dto->distributor_name, $entity->getSupplier()->getName());
        $this->assertSame($dto->order_number, $entity->getSupplierPartNr());
        $this->assertEquals($dto->product_url, $entity->getSupplierProductUrl());
        $this->assertTrue($dto->prices_include_vat);
        $this->assertSame(1234.0, $entity->getAvailableAmount());
        //A stock is only meaningful together with its age, so the time it was retrieved at is stamped along with it
        $this->assertNotNull($entity->getAvailableAmountUpdatedAt());
    }

    public function testConvertPurchaseInfoWithoutAvailableAmount(): void
    {
        $dto = new PurchaseInfoDTO(
            distributor_name: 'TestDistributor',
            order_number: 'TestOrderNumber',
            prices: [],
        );

        $entity = $this->service->convertPurchaseInfo($dto);

        //If the provider does not know the stock, it must stay null (which is different from a stock of 0)
        $this->assertNull($entity->getAvailableAmount());
        $this->assertNull($entity->getAvailableAmountUpdatedAt());
    }

    public function testConvertFileWithName(): void
    {
        $dto = new FileDTO(url: 'https://invalid.com/file.pdf', name: 'TestFile');
        $type = new AttachmentType();


        $entity = $this->service->convertFile($dto, $type);

        $this->assertEquals($dto->name, $entity->getName());
        $this->assertSame($dto->url, $entity->getUrl());
        $this->assertEquals($type, $entity->getAttachmentType());
    }

    public function testConvertFileWithoutName(): void
    {
        $dto = new FileDTO(url: 'https://invalid.invalid/file.pdf');
        $type = new AttachmentType();


        $entity = $this->service->convertFile($dto, $type);

        //If no name is given, the name is derived from the url
        $this->assertSame('file.pdf', $entity->getName());
        $this->assertSame($dto->url, $entity->getUrl());
        $this->assertEquals($type, $entity->getAttachmentType());
    }

    public function testConvertPart(): void
    {
        $parameters = [new ParameterDTO('Test', 'Test'), new ParameterDTO('Duplicate', 'Test'), new ParameterDTO('Test', 'test', group: "Other"), new ParameterDTO('Duplicate', 'ds')];
        $datasheets = [new FileDTO('https://invalid.invalid/file.pdf'), new FileDTO('https://invalid.invalid/file.pdf', name: 'TestFile'), new FileDTO('https://invalid.invalid/file2.pdf', name: 'Duplicate'), new FileDTO('https://invalid.invalid/file3.pdf', name: 'Duplicate')];
        $images = [new FileDTO('https://invalid.invalid/image.png'), new FileDTO('https://invalid.invalid/image2.png', name: 'TestImage2'), new FileDTO('https://invalid.invalid/image3.png', name: "Duplicate")];
        $shopping_infos = [new  PurchaseInfoDTO('TestDistributor', 'TestOrderNumber', [new PriceDTO(1, "10.0", 'EUR')])];

        $dto = new PartDetailDTO(
            provider_key: 'test_provider', provider_id: 'test_id', name: 'TestPart',
            description: 'TestDescription', category: 'TestCategory', manufacturer: 'TestManufacturer',
            mpn: 'TestMPN', preview_image_url: 'https://invalid.invalid/image.png',
            manufacturing_status: ManufacturingStatus::EOL,
            provider_url: 'https://invalid.invalid/test_id',
            footprint: 'DIP8', gtin: "1234567890123", notes: 'TestNotes', datasheets: $datasheets,
            images: $images, parameters: $parameters, vendor_infos: $shopping_infos, mass: 10.4
        );

        $entity = $this->service->convertPart($dto);

        $this->assertSame($dto->name, $entity->getName());
        $this->assertSame($dto->description, $entity->getDescription());
        $this->assertSame($dto->notes, $entity->getComment());

        $this->assertSame($dto->manufacturer, $entity->getManufacturer()->getName());
        $this->assertSame($dto->mpn, $entity->getManufacturerProductNumber());
        $this->assertSame($dto->manufacturing_status, $entity->getManufacturingStatus());

        $this->assertEquals($dto->mass, $entity->getMass());
        $this->assertEquals($dto->footprint, $entity->getFootprint());

        $this->assertEquals($dto->gtin, $entity->getGtin());

        //We just check that the lenghts of parameters, datasheets, images and shopping infos are the same
        //The actual content is tested in the corresponding tests
        $this->assertCount(count($parameters), $entity->getParameters());
        $this->assertCount(count($shopping_infos), $entity->getOrderdetails());

        //Test that duplicate parameters get renamed:
        $this->assertSame('Test', $entity->getParameters()[0]->getName());
        $this->assertSame('Duplicate', $entity->getParameters()[1]->getName());
        $this->assertSame('Test', $entity->getParameters()[2]->getName());
        $this->assertSame('Duplicate (2)', $entity->getParameters()[3]->getName());

        //Datasheets and images are stored as attachments and the duplicates, should be filtered out
        $this->assertCount(6, $entity->getAttachments());
        //The attachments should have the name of the named duplicate file
        $image1 = $entity->getAttachments()[0];
        $this->assertSame('Main image', $image1->getName());

        $image1 = $entity->getAttachments()[1];
        $this->assertSame('TestImage2', $image1->getName());

        $datasheet = $entity->getAttachments()[2];
        $this->assertSame('Duplicate', $datasheet->getName());

        $datasheet = $entity->getAttachments()[3];
        $this->assertSame('TestFile', $datasheet->getName());

        $datasheet = $entity->getAttachments()[4];
        $this->assertSame('Duplicate (2)', $datasheet->getName());

        $datasheet = $entity->getAttachments()[5];
        $this->assertSame('Duplicate (3)', $datasheet->getName());
    }

    public function testConvertPartMergesOffersWithTheSameSupplierAndOrderNumber(): void
    {
        $dto = new PartDetailDTO(
            provider_key: 'test_provider', provider_id: 'test_id', name: 'TestPart', description: 'TestDescription',
            vendor_infos: [
                new PurchaseInfoDTO('TestDistributor', 'ABC-1', [new PriceDTO(1, "10.0", 'EUR')], available_amount: 100.0),
                //The same distributor and order number from another warehouse: a further price tier and more stock
                new PurchaseInfoDTO('TestDistributor', 'ABC-1', [new PriceDTO(1, "12.0", 'EUR'), new PriceDTO(10, "8.0", 'EUR')],
                    product_url: 'https://example.com/abc-1', available_amount: 300.0),
                new PurchaseInfoDTO('TestDistributor', 'ABC-1', [], available_amount: 50.0),
                //Another order number and another distributor stay orderdetails of their own
                new PurchaseInfoDTO('TestDistributor', 'ABC-2', [new PriceDTO(1, "11.0", 'EUR')]),
                new PurchaseInfoDTO('OtherDistributor', 'ABC-1', [new PriceDTO(1, "9.0", 'EUR')]),
            ]
        );

        $orderdetails = $this->service->convertPart($dto)->getOrderdetails();

        $this->assertCount(3, $orderdetails);
        $merged = $orderdetails[0];
        $this->assertSame('ABC-1', $merged->getSupplierPartNr());
        $this->assertSame('TestDistributor', $merged->getSupplier()->getName());
        //The first offer wins for the quantity both have a price for
        $this->assertSame([1.0, 10.0], array_map(static fn($p) => $p->getMinDiscountQuantity(), $merged->getPricedetails()->toArray()));
        $this->assertTrue($merged->getPricedetails()[0]->getPrice()->isEqualTo(10));
        $this->assertSame($merged, $merged->getPricedetails()[1]->getOrderdetail());
        $this->assertSame('https://example.com/abc-1', $merged->getSupplierProductUrl(true));
        //The offers can describe the same stock, so the highest one is taken instead of the sum
        $this->assertSame(300.0, $merged->getAvailableAmount());

        $this->assertSame('ABC-2', $orderdetails[1]->getSupplierPartNr());
        $this->assertSame('OtherDistributor', $orderdetails[2]->getSupplier()->getName());
    }

    public function testConvertPartSortsTheMergedPriceTiers(): void
    {
        $dto = new PartDetailDTO(
            provider_key: 'test_provider', provider_id: 'test_id', name: 'TestPart', description: 'TestDescription',
            vendor_infos: [
                new PurchaseInfoDTO('TestDistributor', 'ABC-1', [new PriceDTO(10, "8.0", 'EUR'), new PriceDTO(100, "6.0", 'EUR')]),
                //The later offer has the lower quantities
                new PurchaseInfoDTO('TestDistributor', 'ABC-1', [new PriceDTO(1, "10.0", 'EUR'), new PriceDTO(50, "7.0", 'EUR')]),
            ]
        );

        $orderdetail = $this->service->convertPart($dto)->getOrderdetails()->first();

        $this->assertSame([1.0, 10.0, 50.0, 100.0], array_map(static fn($p) => $p->getMinDiscountQuantity(), $orderdetail->getPricedetails()->toArray()));
        //The prices for a quantity can be found before the part is saved and loaded from the database again
        $this->assertTrue($orderdetail->findPriceForQty(1)->getPrice()->isEqualTo(10));
        $this->assertTrue($orderdetail->findPriceForQty(60)->getPrice()->isEqualTo(7));
        $this->assertTrue($orderdetail->findPriceForQty(100)->getPrice()->isEqualTo(6));
    }
}
