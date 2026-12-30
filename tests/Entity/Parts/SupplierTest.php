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

namespace App\Tests\Entity\Parts;

use App\Entity\Parts\Supplier;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

final class SupplierTest extends TestCase
{
    public function testSetShippingCostsKeepsObjectIfValueIsUnchanged(): void
    {
        $supplier = new Supplier();
        //SQLite returns numbers without trailing zeros
        $loaded = BigDecimal::of('0.1');
        $supplier->setShippingCosts($loaded);

        //Doctrine compares objects by identity, so the object must stay the same, if the value does not change
        $supplier->setShippingCosts(BigDecimal::of('0.10000'));
        $this->assertSame($loaded, $supplier->getShippingCosts());

        $supplier->setShippingCosts(BigDecimal::of('0.2'));
        $this->assertSame('0.2', (string) $supplier->getShippingCosts());

        $supplier->setShippingCosts(null);
        $this->assertNull($supplier->getShippingCosts());

        //Costs of zero are not the same as no costs
        $supplier->setShippingCosts(BigDecimal::zero());
        $this->assertSame('0', (string) $supplier->getShippingCosts());
    }
}
