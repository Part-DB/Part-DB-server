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

namespace App\Tests\DataTables\Filters\Constraints;

use App\DataTables\Filters\Constraints\BooleanConstraint;
use App\DataTables\Filters\Constraints\ChoiceConstraint;
use App\Entity\Parts\ManufacturingStatus;
use App\Entity\Parts\Part;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ChoiceConstraint::class)]
#[CoversClass(BooleanConstraint::class)]
final class ChoiceAndBooleanConstraintTest extends AbstractConstraintTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createParts([
            'active' => static fn(Part $p) => $p->setManufacturingStatus(ManufacturingStatus::ACTIVE)->setFavorite(true),
            'eol' => static fn(Part $p) => $p->setManufacturingStatus(ManufacturingStatus::EOL),
            'discontinued' => static fn(Part $p) => $p->setManufacturingStatus(ManufacturingStatus::DISCONTINUED)->setFavorite(true),
            'not_set' => static fn(Part $p) => $p->setManufacturingStatus(ManufacturingStatus::NOT_SET),
            //The setter does not allow null, but the DB column is nullable (e.g. for old data)
            'null' => static fn(Part $p) => (new \ReflectionProperty(Part::class, 'manufacturing_status'))->setValue($p, null),
        ]);
    }

    private function createChoiceConstraint(string $operator, array $value): ChoiceConstraint
    {
        return (new ChoiceConstraint('part.manufacturing_status'))->setOperator($operator)->setValue($value);
    }

    public function testChoiceAny(): void
    {
        $this->assertSame(['active'], $this->matchingParts($this->createChoiceConstraint('ANY', [ManufacturingStatus::ACTIVE->value])));
        $this->assertSame(['discontinued', 'eol'], $this->matchingParts($this->createChoiceConstraint('ANY',
            [ManufacturingStatus::EOL->value, ManufacturingStatus::DISCONTINUED->value])));
    }

    public function testChoiceNone(): void
    {
        $this->assertSame(['active', 'not_set', 'null'], $this->matchingParts($this->createChoiceConstraint('NONE',
            [ManufacturingStatus::EOL->value, ManufacturingStatus::DISCONTINUED->value])));
    }

    public function testChoiceDisabled(): void
    {
        $all = ['active', 'discontinued', 'eol', 'not_set', 'null'];

        $constraint = new ChoiceConstraint('part.manufacturing_status');
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint));

        //An empty selection does not filter anything
        $constraint = $this->createChoiceConstraint('ANY', []);
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint));
    }

    public function testChoiceInvalidOperatorThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->matchingParts($this->createChoiceConstraint('ALL', [ManufacturingStatus::ACTIVE->value]));
    }

    public function testBoolean(): void
    {
        $this->assertSame(['active', 'discontinued'], $this->matchingParts(new BooleanConstraint('part.favorite', value: true)));
        $this->assertSame(['eol', 'not_set', 'null'], $this->matchingParts(new BooleanConstraint('part.favorite', value: false)));

        $constraint = new BooleanConstraint('part.favorite');
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(5, $this->matchingParts($constraint));
    }
}
