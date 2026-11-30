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
            'no_min_amount' => static fn(Part $p) => $p->setMinAmount(0),
        ]);
    }

    public function testLessThanDesired(): void
    {
        $this->assertSame(['below', 'expired', 'no_lots', 'unknown_amount'],
            $this->matchingParts(new LessThanDesiredConstraint(default_value: true), groupBy: true));
    }

    public function testNotLessThanDesired(): void
    {
        $this->assertSame(['above', 'exactly', 'no_min_amount', 'not_expired'],
            $this->matchingParts(new LessThanDesiredConstraint(default_value: false), groupBy: true));
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $constraint = new LessThanDesiredConstraint();
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(8, $this->matchingParts($constraint, groupBy: true));
    }
}
