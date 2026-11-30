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

use App\DataTables\Filters\Constraints\TextConstraint;
use App\Entity\Parts\Part;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(TextConstraint::class)]
final class TextConstraintTest extends AbstractConstraintTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createParts([
            'res_10k' => static fn(Part $p) => $p->setDescription('Resistor 10k'),
            'res_100k' => static fn(Part $p) => $p->setDescription('resistor 100k'),
            'cap_percent' => static fn(Part $p) => $p->setDescription('Capacitor 50%'),
            'cap_500' => static fn(Part $p) => $p->setDescription('Capacitor 500'),
            'cap_underscore' => static fn(Part $p) => $p->setDescription('Cap_500'),
            'cap_space' => static fn(Part $p) => $p->setDescription('Cap 500'),
            'empty' => static fn(Part $p) => $p->setDescription(''),
        ]);
    }

    public static function operatorProvider(): \Iterator
    {
        yield 'equal' => ['=', 'Cap_500', ['cap_underscore']];
        yield 'not equal' => ['!=', 'Cap_500', ['cap_500', 'cap_percent', 'cap_space', 'empty', 'res_100k', 'res_10k']];
        yield 'starts (case insensitive)' => ['STARTS', 'RES', ['res_100k', 'res_10k']];
        yield 'ends' => ['ENDS', '0k', ['res_100k', 'res_10k']];
        yield 'contains' => ['CONTAINS', 'apacitor', ['cap_500', 'cap_percent']];
        //% and _ are matched literally for STARTS/ENDS/CONTAINS
        yield 'contains percent literally' => ['CONTAINS', '50%', ['cap_percent']];
        yield 'contains underscore literally' => ['CONTAINS', 'p_5', ['cap_underscore']];
        yield 'starts with underscore literally' => ['STARTS', 'Cap_', ['cap_underscore']];
        yield 'ends with percent literally' => ['ENDS', '%', ['cap_percent']];
        //LIKE allows the user to use wildcards
        yield 'like with underscore wildcard' => ['LIKE', 'Cap_500', ['cap_space', 'cap_underscore']];
        yield 'like with percent wildcard' => ['LIKE', 'res%k', ['res_100k', 'res_10k']];
        yield 'like without wildcard is exact (case insensitive)' => ['LIKE', 'resistor 10k', ['res_10k']];
        yield 'regex' => ['REGEX', '^Cap(acitor)? 50', ['cap_500', 'cap_percent', 'cap_space']];
    }

    #[DataProvider('operatorProvider')]
    public function testOperators(string $operator, string $value, array $expected): void
    {
        $constraint = new TextConstraint('part.description');
        $constraint->setOperator($operator);
        $constraint->setValue($value);

        $this->assertSame($expected, $this->matchingParts($constraint));
    }

    public function testNotEqualIncludesNullValues(): void
    {
        $this->createParts([
            'ipn_a' => static fn(Part $p) => $p->setIpn('IPN-A'),
            'ipn_b' => static fn(Part $p) => $p->setIpn('IPN-B'),
        ]);

        $constraint = new TextConstraint('part.ipn');
        $constraint->setOperator('!=');
        $constraint->setValue('IPN-A');

        //All parts without IPN are not equal to IPN-A, so they must be included in the result
        $this->assertSame(['cap_500', 'cap_percent', 'cap_space', 'cap_underscore', 'empty', 'ipn_b', 'res_100k', 'res_10k'],
            $this->matchingParts($constraint));
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $all = ['cap_500', 'cap_percent', 'cap_space', 'cap_underscore', 'empty', 'res_100k', 'res_10k'];

        $constraint = new TextConstraint('part.description');
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint));

        //Operator without value
        $constraint->setOperator('=');
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint));

        //Value without operator
        $constraint->setOperator('');
        $constraint->setValue('Cap_500');
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint));
    }

    public function testEmptyValueIsEnabled(): void
    {
        $constraint = new TextConstraint('part.description');
        $constraint->setOperator('=');
        $constraint->setValue('');

        $this->assertTrue($constraint->isEnabled());
        $this->assertSame(['empty'], $this->matchingParts($constraint));
    }

    public function testInvalidOperatorThrows(): void
    {
        $constraint = new TextConstraint('part.description');
        $constraint->setOperator('DROP TABLE');
        $constraint->setValue('x');

        $this->expectException(\RuntimeException::class);
        $this->matchingParts($constraint);
    }
}
