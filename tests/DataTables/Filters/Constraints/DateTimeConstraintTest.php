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

use App\DataTables\Filters\Constraints\DateTimeConstraint;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(DateTimeConstraint::class)]
final class DateTimeConstraintTest extends AbstractConstraintTestCase
{
    private const JOINS = ['lot' => 'part.partLots'];

    protected function setUp(): void
    {
        parent::setUp();

        $withExpiration = static fn(string $date) => static function (Part $part) use ($date): void {
            $part->addPartLot((new PartLot())->setExpirationDate(new \DateTimeImmutable($date)));
        };

        $this->createParts([
            'jan' => $withExpiration('2025-01-15 12:00:00'),
            'feb' => $withExpiration('2025-02-15 12:00:00'),
            'mar' => $withExpiration('2025-03-15 12:00:00'),
            'no_date' => static fn(Part $part) => $part->addPartLot(new PartLot()),
        ]);
    }

    public static function operatorProvider(): \Iterator
    {
        yield ['<', '2025-02-15 12:00:00', null, ['jan']];
        yield ['<=', '2025-02-15 12:00:00', null, ['feb', 'jan']];
        yield ['>', '2025-02-15 12:00:00', null, ['mar']];
        yield ['>=', '2025-02-15 12:00:00', null, ['feb', 'mar']];
        yield ['=', '2025-02-15 12:00:00', null, ['feb']];
        yield ['BETWEEN', '2025-01-01', '2025-02-28', ['feb', 'jan']];
        //BETWEEN is inclusive on both ends
        yield ['BETWEEN', '2025-01-15 12:00:00', '2025-03-15 12:00:00', ['feb', 'jan', 'mar']];
        yield ['BETWEEN', '2025-04-01', '2025-05-01', []];
    }

    #[DataProvider('operatorProvider')]
    public function testOperators(string $operator, string $value1, ?string $value2, array $expected): void
    {
        $constraint = new DateTimeConstraint('lot.expiration_date', value1: new \DateTimeImmutable($value1),
            operator: $operator, value2: $value2 !== null ? new \DateTimeImmutable($value2) : null);

        $this->assertSame($expected, $this->matchingParts($constraint, leftJoins: self::JOINS));
    }

    public function testNotEqualIncludesNullValues(): void
    {
        $constraint = new DateTimeConstraint('lot.expiration_date', value1: new \DateTimeImmutable('2025-02-15 12:00:00'), operator: '!=');

        //A lot without expiration date is not equal to the given date
        $this->assertSame(['jan', 'mar', 'no_date'], $this->matchingParts($constraint, leftJoins: self::JOINS));
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $all = ['feb', 'jan', 'mar', 'no_date'];

        $constraint = new DateTimeConstraint('lot.expiration_date', operator: '<');
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint, leftJoins: self::JOINS));

        $constraint = new DateTimeConstraint('lot.expiration_date', value1: new \DateTimeImmutable());
        $this->assertFalse($constraint->isEnabled());
        $this->assertSame($all, $this->matchingParts($constraint, leftJoins: self::JOINS));
    }

    public function testBetweenWithoutSecondValueThrows(): void
    {
        $constraint = new DateTimeConstraint('lot.expiration_date', value1: new \DateTimeImmutable('2025-01-01'), operator: 'BETWEEN');

        $this->expectException(\RuntimeException::class);
        $this->matchingParts($constraint, leftJoins: self::JOINS);
    }

    public function testInvalidOperatorThrows(): void
    {
        $constraint = new DateTimeConstraint('lot.expiration_date', value1: new \DateTimeImmutable('2025-01-01'), operator: 'LIKE');

        $this->expectException(\RuntimeException::class);
        $this->matchingParts($constraint, leftJoins: self::JOINS);
    }
}
