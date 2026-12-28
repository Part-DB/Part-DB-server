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

namespace App\Tests\DataTables\Filters\Constraints\Part;

use App\DataTables\Filters\Constraints\Part\LessThanDesiredConstraint;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Tests\DataTables\Filters\Constraints\AbstractConstraintTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(LessThanDesiredConstraint::class)]
final class LessThanDesiredConstraintTest extends AbstractConstraintTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $lot = static fn(float $amount): PartLot => (new PartLot())->setAmount($amount);

        $unit = new MeasurementUnit();
        $unit->setName('Test unit');
        $unit->setIsInteger(false);
        $this->entityManager->persist($unit);

        $this->createParts([
            'below' => static fn(Part $p) => $p->setMinAmount(5)->addPartLot($lot(3)),
            'exactly' => static fn(Part $p) => $p->setMinAmount(5)->addPartLot($lot(2))->addPartLot($lot(3)),
            'above' => static fn(Part $p) => $p->setMinAmount(5)->addPartLot($lot(10)),
            //Lots with unknown amount are not counted
            'unknown_amount' => static fn(Part $p) => $p->setMinAmount(5)->addPartLot($lot(10)->setInstockUnknown(true)),
            //Expired lots are not counted
            'expired' => static fn(Part $p) => $p->setMinAmount(5)->addPartLot($lot(10)->setExpirationDate(new \DateTimeImmutable('-1 day'))),
            'not_expired' => static fn(Part $p) => $p->setMinAmount(5)->addPartLot($lot(10)->setExpirationDate(new \DateTimeImmutable('+1 year'))),
            'no_lots' => static fn(Part $p) => $p->setMinAmount(1),
            //The sum of these amounts is slightly less than 0.8 with floating point numbers
            'float_noise' => static fn(Part $p) => $p->setPartUnit($unit)->setMinAmount(0.8)->addPartLot($lot(0.7))->addPartLot($lot(0.1)),
            'float_below' => static fn(Part $p) => $p->setPartUnit($unit)->setMinAmount(0.8)->addPartLot($lot(0.7999)),
            'no_min_amount' => static fn(Part $p) => $p->setMinAmount(0),
        ]);
    }

    public function testLessThanDesired(): void
    {
        $this->assertSame(['below', 'expired', 'float_below', 'no_lots', 'unknown_amount'],
            $this->matchingParts(new LessThanDesiredConstraint(default_value: true), groupBy: true));
    }

    public function testNotLessThanDesired(): void
    {
        $this->assertSame(['above', 'exactly', 'float_noise', 'no_min_amount', 'not_expired'],
            $this->matchingParts(new LessThanDesiredConstraint(default_value: false), groupBy: true));
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $constraint = new LessThanDesiredConstraint();
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(10, $this->matchingParts($constraint, groupBy: true));
    }
}
