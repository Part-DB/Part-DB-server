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

use App\DataTables\Filters\Constraints\Part\ParameterConstraint;
use App\DataTables\Filters\Constraints\Part\ParameterValueConstraint;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Part;
use App\Tests\DataTables\Filters\Constraints\AbstractConstraintTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(ParameterConstraint::class)]
#[CoversClass(ParameterValueConstraint::class)]
final class ParameterConstraintTest extends AbstractConstraintTestCase
{
    /**
     * @param  array{0: ?float, 1: ?float, 2: ?float}  $values  [min, typical, max]
     */
    private static function param(string $name, string $symbol, string $unit, array $values = [null, null, null], string $text = ''): PartParameter
    {
        return (new PartParameter())->setName($name)->setSymbol($symbol)->setUnit($unit)
            ->setValueMin($values[0])->setValueTypical($values[1])->setValueMax($values[2])->setValueText($text);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createParts([
            'res_10k' => static function (Part $p): void {
                $p->addParameter(self::param('Resistance', 'R', 'Ohm', [null, 10000.0, null]));
                $p->addParameter(self::param('Tolerance', '', '%', [null, 1.0, null]));
            },
            'res_100k' => static fn(Part $p) => $p->addParameter(self::param('Resistance', 'R', 'Ohm', [null, 100000.0, null])),
            'cap_100n' => static function (Part $p): void {
                $p->addParameter(self::param('Capacitance', 'C', 'F', [null, 100e-9, null]));
                $p->addParameter(self::param('Dielectric', '', '', text: 'X7R'));
            },
            'regulator' => static fn(Part $p) => $p->addParameter(self::param('Input voltage', 'V_in', 'V', [4.5, null, 28.0])),
            'min_only' => static fn(Part $p) => $p->addParameter(self::param('Input voltage', 'V_in', 'V', [100.0, null, null])),
            'no_params' => static fn(Part $p) => null,
        ]);
    }

    public function testWithoutSubConstraintsMatchesPartsWithAnyParameter(): void
    {
        $this->assertSame(['cap_100n', 'min_only', 'regulator', 'res_100k', 'res_10k'], $this->matchingParts(new ParameterConstraint()));
    }

    public function testFilterByNameSymbolAndUnit(): void
    {
        $this->assertSame(['res_100k', 'res_10k'], $this->matchingParts((new ParameterConstraint())->setName('Resistance')));
        $this->assertSame(['cap_100n'], $this->matchingParts((new ParameterConstraint())->setSymbol('C')));
        $this->assertSame(['res_10k'], $this->matchingParts((new ParameterConstraint())->setUnit('%')));
        //All given properties must match on the same parameter
        $this->assertSame([], $this->matchingParts((new ParameterConstraint())->setName('Resistance')->setUnit('%')));
    }

    public function testFilterByValueText(): void
    {
        $constraint = (new ParameterConstraint())->setName('Dielectric');
        $constraint->getValueText()->setOperator('=')->setValue('X7R');
        $this->assertSame(['cap_100n'], $this->matchingParts($constraint));

        $constraint->getValueText()->setValue('C0G');
        $this->assertSame([], $this->matchingParts($constraint));
    }

    public function testFilterByValue(): void
    {
        $constraint = (new ParameterConstraint())->setName('Resistance');
        $constraint->getValue()->setOperator('>');
        $constraint->getValue()->setValue1(50000);
        $this->assertSame(['res_100k'], $this->matchingParts($constraint));

        //The value must belong to the same parameter as the name: res_10k has a tolerance of 1, but not a resistance of 1
        $constraint = (new ParameterConstraint())->setName('Resistance');
        $constraint->getValue()->setOperator('=');
        $constraint->getValue()->setValue1(1);
        $this->assertSame([], $this->matchingParts($constraint));
    }

    public function testMultipleParameterConstraintsAreCombined(): void
    {
        $resistance = (new ParameterConstraint())->setName('Resistance');
        $tolerance = (new ParameterConstraint())->setName('Tolerance');

        $qb = $this->entityManager->createQueryBuilder()
            ->select('part.name')->from(Part::class, 'part')
            ->where('part.name LIKE :__prefix')->setParameter('__prefix', self::PREFIX.'%');
        $resistance->apply($qb);
        $tolerance->apply($qb);

        $this->assertSame([self::PREFIX.'res_10k'], array_column($qb->getQuery()->getArrayResult(), 'name'));
    }

    public static function rangeOperatorProvider(): \Iterator
    {
        //The regulator has an input voltage range of 4.5 V to 28 V, min_only one of 100 V to infinity
        yield ['IN_RANGE', 12, null, ['regulator']];
        yield ['IN_RANGE', 30, null, []];
        yield ['IN_RANGE', 4.5, null, ['regulator']];
        yield ['NOT_IN_RANGE', 30, null, ['min_only', 'regulator']];
        yield ['NOT_IN_RANGE', 12, null, ['min_only']];
        //A value above the min of a range without max is inside of the (open) range
        yield ['NOT_IN_RANGE', 200, null, ['regulator']];
        //The given value is greater/less than the value range
        yield ['GREATER_THAN_RANGE', 30, null, ['regulator']];
        yield ['GREATER_THAN_RANGE', 28, null, []];
        yield ['GREATER_EQUAL_RANGE', 28, null, ['regulator']];
        yield ['LESS_THAN_RANGE', 3.3, null, ['min_only', 'regulator']];
        yield ['LESS_THAN_RANGE', 4.5, null, ['min_only']];
        yield ['LESS_EQUAL_RANGE', 4.5, null, ['min_only', 'regulator']];
        yield ['RANGE_IN_RANGE', 5, 24, ['regulator']];
        yield ['RANGE_IN_RANGE', 3.3, 24, []];
        yield ['RANGE_INTERSECT_RANGE', 3.3, 5, ['regulator']];
        yield ['RANGE_INTERSECT_RANGE', 30, 40, []];
        yield ['RANGE_INTERSECT_RANGE', 30, 150, ['min_only']];
    }

    #[DataProvider('rangeOperatorProvider')]
    public function testRangeOperators(string $operator, float|int $value1, float|int|null $value2, array $expected): void
    {
        $constraint = (new ParameterConstraint())->setName('Input voltage');
        $constraint->getValue()->setOperator($operator);
        $constraint->getValue()->setValue1($value1);
        $constraint->getValue()->setValue2($value2);

        $this->assertSame($expected, $this->matchingParts($constraint));
    }

    public static function typicalValueRangeOperatorProvider(): \Iterator
    {
        //A parameter with only a typical value is treated as a range consisting of this single value
        yield ['IN_RANGE', 10000, ['res_10k']];
        yield ['NOT_IN_RANGE', 10000, ['res_100k']];
        yield ['NOT_IN_RANGE', 50000, ['res_100k', 'res_10k']];
        yield ['GREATER_THAN_RANGE', 50000, ['res_10k']];
        yield ['LESS_THAN_RANGE', 50000, ['res_100k']];
    }

    #[DataProvider('typicalValueRangeOperatorProvider')]
    public function testRangeOperatorsOnTypicalValue(string $operator, float|int $value1, array $expected): void
    {
        $constraint = (new ParameterConstraint())->setName('Resistance');
        $constraint->getValue()->setOperator($operator);
        $constraint->getValue()->setValue1($value1);

        $this->assertSame($expected, $this->matchingParts($constraint));
    }
}
