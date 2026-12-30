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

namespace App\Tests\Helpers;

use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Helpers\AmountHelper;
use PHPUnit\Framework\TestCase;

final class AmountHelperTest extends TestCase
{
    public function testRoundRemovesFloatingPointNoise(): void
    {
        $this->assertNotSame(0.3, 0.1 + 0.2);
        $this->assertSame(0.3, AmountHelper::round(0.1 + 0.2));
        $this->assertSame(0.2, AmountHelper::round(0.3 - 0.1));
        //Small and large amounts are kept
        $this->assertSame(0.000001, AmountHelper::round(0.000001));
        $this->assertSame(123456789.123, AmountHelper::round(123456789.123));
    }

    public function testRoundForPart(): void
    {
        //Without a unit, parts are counted in whole pieces
        $this->assertSame(3.0, AmountHelper::roundForPart(2.6, new Part()));

        $part = (new Part())->setPartUnit((new MeasurementUnit())->setIsInteger(false));
        $this->assertSame(2.6, AmountHelper::roundForPart(2.6, $part));
        $this->assertSame(0.3, AmountHelper::roundForPart(0.1 + 0.2, $part));

        $this->assertSame(0.3, AmountHelper::roundForPart(0.1 + 0.2, null));
    }

    public function testSettersDoNotStoreNoise(): void
    {
        $lot = (new PartLot())->setAmount(0.1 + 0.2);
        $this->assertSame(0.3, (new \ReflectionProperty(PartLot::class, 'amount'))->getValue($lot));

        $part = (new Part())->setMinAmount(0.1 + 0.2);
        $this->assertSame(0.3, (new \ReflectionProperty(Part::class, 'minamount'))->getValue($part));
    }
}
