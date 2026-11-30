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

use App\DataTables\Filters\Constraints\EntityConstraint;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\Services\Trees\NodesListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(EntityConstraint::class)]
final class EntityConstraintTest extends AbstractConstraintTestCase
{
    private ?NodesListBuilder $nodesListBuilder = null;
    /** @var array<string, Footprint> */
    private array $footprints = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->nodesListBuilder = self::getContainer()->get(NodesListBuilder::class);

        //Footprint tree: root -> child -> grandchild, other
        $root = $this->createFootprint('root');
        $child = $this->createFootprint('child', $root);
        $grandchild = $this->createFootprint('grandchild', $child);
        $other = $this->createFootprint('other');
        $this->footprints = ['root' => $root, 'child' => $child, 'grandchild' => $grandchild, 'other' => $other];
        foreach ($this->footprints as $footprint) {
            $this->entityManager->persist($footprint);
        }

        $this->createParts([
            'in_root' => static fn(Part $p) => $p->setFootprint($root),
            'in_child' => static fn(Part $p) => $p->setFootprint($child),
            'in_grandchild' => static fn(Part $p) => $p->setFootprint($grandchild),
            'in_other' => static fn(Part $p) => $p->setFootprint($other),
            'without' => static fn(Part $p) => $p->setFootprint(null),
        ]);
    }

    private function createFootprint(string $name, ?Footprint $parent = null): Footprint
    {
        $footprint = new Footprint();
        $footprint->setName(self::PREFIX.$name);
        $footprint->setParent($parent);

        return $footprint;
    }

    private function createConstraint(string $operator, ?string $footprint): EntityConstraint
    {
        return new EntityConstraint($this->nodesListBuilder, Footprint::class, 'part.footprint',
            value: $footprint !== null ? $this->footprints[$footprint] : null, operator: $operator);
    }

    public static function operatorProvider(): \Iterator
    {
        yield ['=', 'child', ['in_child']];
        //Null values must be included for !=, as they are not equal to the given value
        yield ['!=', 'child', ['in_grandchild', 'in_other', 'in_root', 'without']];
        yield ['INCLUDING_CHILDREN', 'root', ['in_child', 'in_grandchild', 'in_root']];
        yield ['INCLUDING_CHILDREN', 'child', ['in_child', 'in_grandchild']];
        yield ['INCLUDING_CHILDREN', 'grandchild', ['in_grandchild']];
        yield ['EXCLUDING_CHILDREN', 'child', ['in_other', 'in_root', 'without']];
        yield ['EXCLUDING_CHILDREN', 'root', ['in_other', 'without']];
        //A null value means "no element assigned"
        yield ['=', null, ['without']];
        yield ['INCLUDING_CHILDREN', null, ['without']];
        yield ['!=', null, ['in_child', 'in_grandchild', 'in_other', 'in_root']];
        yield ['EXCLUDING_CHILDREN', null, ['in_child', 'in_grandchild', 'in_other', 'in_root']];
    }

    #[DataProvider('operatorProvider')]
    public function testOperators(string $operator, ?string $footprint, array $expected): void
    {
        $this->assertSame($expected, $this->matchingParts($this->createConstraint($operator, $footprint)));
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $constraint = new EntityConstraint($this->nodesListBuilder, Footprint::class, 'part.footprint');
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(5, $this->matchingParts($constraint));
    }

    public function testInvalidOperatorThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->matchingParts($this->createConstraint('LIKE', 'root'));
    }

    public function testStructuralOperatorsOnlyAllowedForStructuralEntities(): void
    {
        $structural = new EntityConstraint($this->nodesListBuilder, Footprint::class, 'part.footprint');
        $this->assertTrue($structural->isStructural());
        $this->assertSame(['=', '!=', 'INCLUDING_CHILDREN', 'EXCLUDING_CHILDREN'], $structural->getAllowedOperatorValues());

        $nonStructural = new EntityConstraint(null, User::class, 'lot.owner', operator: 'INCLUDING_CHILDREN');
        $this->assertFalse($nonStructural->isStructural());
        $this->assertSame(['=', '!='], $nonStructural->getAllowedOperatorValues());

        $nonStructural->setValue($this->entityManager->find(User::class, 1));
        $this->expectException(\RuntimeException::class);
        $nonStructural->apply($this->entityManager->createQueryBuilder()->select('part')->from(Part::class, 'part'));
    }

    public function testStructuralEntityNeedsNodesListBuilder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EntityConstraint(null, Footprint::class, 'part.footprint');
    }

    public static function classProvider(): \Iterator
    {
        yield [Footprint::class];
    }

    /**
     * The class is passed as plain string, as the type of the value is only known at runtime (e.g. when coming from a form)
     */
    #[DataProvider('classProvider')]
    public function testSetValueChecksClass(string $class): void
    {
        $constraint = new EntityConstraint($this->nodesListBuilder, $class, 'part.footprint');
        $constraint->setValue($this->footprints['root']);
        $this->assertSame($this->footprints['root'], $constraint->getValue());

        $this->expectException(\InvalidArgumentException::class);
        $constraint->setValue(new Manufacturer());
    }
}
