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

namespace App\Tests\Entity\Parts;

use App\Entity\Parts\Part;
use App\Entity\PriceInformations\Orderdetail;
use PHPUnit\Framework\TestCase;

final class ManufacturerLeadTimeTest extends TestCase
{
    private function orderdetail(?int $leadTimeDays, bool $obsolete = false): Orderdetail
    {
        return (new Orderdetail())->setAvailability(null, $leadTimeDays)->setObsolete($obsolete);
    }

    public function testUnknownWithoutEnteredAndSupplierLeadTime(): void
    {
        $part = new Part();
        $part->addOrderdetail($this->orderdetail(null));

        $this->assertNull($part->getSuppliersLeadTimeDays());
        $this->assertNull($part->getEffectiveManufacturerLeadTimeWeeks());
    }

    public function testMedianLeadTimeOfTheNotObsoleteSuppliers(): void
    {
        $part = new Part();
        $part->addOrderdetail($this->orderdetail(73));
        $part->addOrderdetail($this->orderdetail(30));
        $part->addOrderdetail($this->orderdetail(1001));
        $part->addOrderdetail($this->orderdetail(700, obsolete: true));
        $part->addOrderdetail($this->orderdetail(null));

        //A single outlier (1001 days) does not change the median
        $this->assertSame(73.0, $part->getSuppliersLeadTimeDays());
        $this->assertSame(10.4, $part->getEffectiveManufacturerLeadTimeWeeks());
    }

    public function testMedianOfAnEvenNumberOfLeadTimesIsTheMeanOfTheMiddleOnes(): void
    {
        $part = new Part();
        $part->addOrderdetail($this->orderdetail(63));
        $part->addOrderdetail($this->orderdetail(1001));
        $part->addOrderdetail($this->orderdetail(14));
        $part->addOrderdetail($this->orderdetail(70));

        $this->assertSame(66.5, $part->getSuppliersLeadTimeDays());
        $this->assertSame(9.5, $part->getEffectiveManufacturerLeadTimeWeeks());

        $single = new Part();
        $single->addOrderdetail($this->orderdetail(56));
        $this->assertSame(56.0, $single->getSuppliersLeadTimeDays());
    }

    public function testEnteredLeadTimeHasPriority(): void
    {
        $part = new Part();
        $part->addOrderdetail($this->orderdetail(350));
        $part->setManufacturerLeadTimeWeeks(12);

        $this->assertSame(12.0, $part->getEffectiveManufacturerLeadTimeWeeks());

        $part->setManufacturerLeadTimeWeeks(0);
        $this->assertSame(0.0, $part->getEffectiveManufacturerLeadTimeWeeks());

        $part->setManufacturerLeadTimeWeeks(null);
        $this->assertSame(50.0, $part->getEffectiveManufacturerLeadTimeWeeks());
    }

    public function testNoteIsNeverNull(): void
    {
        $part = new Part();
        $part->setManufacturerLeadTimeNote(null);

        $this->assertSame('', $part->getManufacturerLeadTimeNote());
    }
}
