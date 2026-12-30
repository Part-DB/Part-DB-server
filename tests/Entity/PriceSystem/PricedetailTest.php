<?php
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

declare(strict_types=1);

namespace App\Tests\Entity\PriceSystem;

use App\Entity\Parts\Part;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

final class PricedetailTest extends TestCase
{
    public function testGetPricePerUnit(): void
    {
        $pricedetail = new Pricedetail();
        $pricedetail->setPrice(BigDecimal::of('100.234'));

        $this->assertSame('100.23400', (string) $pricedetail->getPricePerUnit());

        $pricedetail->setPriceRelatedQuantity(2.3);
        $this->assertSame('43.58000', (string) $pricedetail->getPricePerUnit());
        $this->assertSame('139.45600', (string) $pricedetail->getPricePerUnit('3.2'));

        $pricedetail->setPrice(BigDecimal::of('10000000.2345')); //Ten million
        $pricedetail->setPriceRelatedQuantity(1.234e9); //100 billion
        $this->assertSame('0.00810', (string) $pricedetail->getPricePerUnit());
    }

    public function testSetPriceKeepsObjectIfValueIsUnchanged(): void
    {
        $pricedetail = new Pricedetail();
        //SQLite returns prices without trailing zeros
        $loaded_price = BigDecimal::of('0.1');
        (new \ReflectionProperty(Pricedetail::class, 'price'))->setValue($pricedetail, $loaded_price);

        //Doctrine compares objects by identity, so the object must stay the same, if the value does not change
        $pricedetail->setPrice(BigDecimal::of('0.10000'));
        $this->assertSame($loaded_price, $pricedetail->getPrice());

        $pricedetail->setPrice(BigDecimal::of('0.2'));
        $this->assertSame('0.20000', (string) $pricedetail->getPrice());
    }

    public function testGetPriceRelatedQuantity(): void
    {
        $pricedetail = new Pricedetail();
        $part = $this->createStub(Part::class);
        $part->method('useFloatAmount')->willReturn(false);
        $orderdetail = $this->createStub(Orderdetail::class);
        $orderdetail->method('getPart')->willReturn($part);

        $part2 = $this->createStub(Part::class);
        $part2->method('useFloatAmount')->willReturn(true);
        $orderdetail2 = $this->createStub(Orderdetail::class);
        $orderdetail2->method('getPart')->willReturn($part2);

        //By default a price detail returns 1
        $this->assertEqualsWithDelta(1.0, $pricedetail->getPriceRelatedQuantity(), PHP_FLOAT_EPSILON);

        $pricedetail->setOrderdetail($orderdetail);
        $pricedetail->setPriceRelatedQuantity(10.23);
        $this->assertEqualsWithDelta(10.0, $pricedetail->getPriceRelatedQuantity(), PHP_FLOAT_EPSILON);
        //Price related quantity must not be zero!
        $pricedetail->setPriceRelatedQuantity(0.23);
        $this->assertEqualsWithDelta(1.0, $pricedetail->getPriceRelatedQuantity(), PHP_FLOAT_EPSILON);

        //With a part that has a float amount unit, also values like 0.23 can be returned
        $pricedetail->setOrderdetail($orderdetail2);
        $this->assertEqualsWithDelta(0.23, $pricedetail->getPriceRelatedQuantity(), PHP_FLOAT_EPSILON);
    }

    public function testGetMinDiscountQuantity(): void
    {
        $pricedetail = new Pricedetail();
        $part = $this->createStub(Part::class);
        $part->method('useFloatAmount')->willReturn(false);
        $orderdetail = $this->createStub(Orderdetail::class);
        $orderdetail->method('getPart')->willReturn($part);

        $part2 = $this->createStub(Part::class);
        $part2->method('useFloatAmount')->willReturn(true);
        $orderdetail2 = $this->createStub(Orderdetail::class);
        $orderdetail2->method('getPart')->willReturn($part2);

        //By default a price detail returns 1
        $this->assertEqualsWithDelta(1.0, $pricedetail->getMinDiscountQuantity(), PHP_FLOAT_EPSILON);

        $pricedetail->setOrderdetail($orderdetail);
        $pricedetail->setMinDiscountQuantity(10.23);
        $this->assertEqualsWithDelta(10.0, $pricedetail->getMinDiscountQuantity(), PHP_FLOAT_EPSILON);
        //Price related quantity must not be zero!
        $pricedetail->setMinDiscountQuantity(0.23);
        $this->assertEqualsWithDelta(1.0, $pricedetail->getMinDiscountQuantity(), PHP_FLOAT_EPSILON);

        //With a part that has a float amount unit, also values like 0.23 can be returned
        $pricedetail->setOrderdetail($orderdetail2);
        $this->assertEqualsWithDelta(0.23, $pricedetail->getMinDiscountQuantity(), PHP_FLOAT_EPSILON);
    }
}
