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

use App\DataTables\Filters\Constraints\Part\TagsConstraint;
use App\Entity\Parts\Part;
use App\Tests\DataTables\Filters\Constraints\AbstractConstraintTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(TagsConstraint::class)]
final class TagsConstraintTest extends AbstractConstraintTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createParts([
            'smd_resistor' => static fn(Part $p) => $p->setTags('SMD,resistor'),
            'tht_resistor' => static fn(Part $p) => $p->setTags('THT,resistor,precise'),
            'resistor_array' => static fn(Part $p) => $p->setTags('resistor-array'),
            'only_smd' => static fn(Part $p) => $p->setTags('smd'),
            'underscore' => static fn(Part $p) => $p->setTags('a_b'),
            'no_tags' => static fn(Part $p) => $p->setTags(''),
        ]);
    }

    public static function operatorProvider(): \Iterator
    {
        //Tags must match exactly (case insensitive), not as substring
        yield ['ANY', 'resistor', ['smd_resistor', 'tht_resistor']];
        yield ['ANY', 'SMD', ['only_smd', 'smd_resistor']];
        yield ['ANY', 'precise', ['tht_resistor']];
        yield ['ANY', 'smd,tht', ['only_smd', 'smd_resistor', 'tht_resistor']];
        yield ['ALL', 'smd,resistor', ['smd_resistor']];
        yield ['ALL', 'resistor', ['smd_resistor', 'tht_resistor']];
        yield ['NONE', 'resistor', ['no_tags', 'only_smd', 'resistor_array', 'underscore']];
        yield ['NONE', 'smd,tht', ['no_tags', 'resistor_array', 'underscore']];
        //Leading and trailing commas are ignored
        yield ['ANY', ',precise,', ['tht_resistor']];
        //_ and % are matched literally
        yield ['ANY', 'a_b', ['underscore']];
        yield ['ANY', 'a%', []];
    }

    #[DataProvider('operatorProvider')]
    public function testOperators(string $operator, string $value, array $expected): void
    {
        $constraint = (new TagsConstraint('part.tagEntities'))->setOperator($operator)->setValue($value);

        $this->assertSame($expected, $this->matchingParts($constraint));
    }

    public function testGetTags(): void
    {
        $constraint = (new TagsConstraint('part.tagEntities'))->setValue(',a,b,');
        $this->assertSame(['a', 'b'], $constraint->getTags());
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $constraint = new TagsConstraint('part.tagEntities');
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(6, $this->matchingParts($constraint));

        $constraint->setValue('smd');
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(6, $this->matchingParts($constraint));
    }

    public function testInvalidOperatorThrows(): void
    {
        $constraint = (new TagsConstraint('part.tagEntities'))->setOperator('=')->setValue('smd');

        $this->expectException(\RuntimeException::class);
        $this->matchingParts($constraint);
    }
}
