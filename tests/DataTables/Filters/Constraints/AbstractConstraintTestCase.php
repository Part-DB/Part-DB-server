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

use App\DataTables\Filters\FilterInterface;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Base class for filter constraint tests. Creates parts with a unique name prefix (the DB changes are rolled back
 * by the DAMA extension after each test), applies a constraint on a query restricted to these parts and returns the
 * names of the matching parts.
 */
abstract class AbstractConstraintTestCase extends KernelTestCase
{
    protected const PREFIX = 'constraint_test_';

    protected ?EntityManagerInterface $entityManager = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Creates and persists a part for each entry. The callable receives the part to configure it.
     * The name of the part is the key prefixed with self::PREFIX.
     * @param  array<string, callable(Part): mixed>  $parts
     */
    protected function createParts(array $parts): void
    {
        $category = $this->entityManager->find(Category::class, 1);
        foreach ($parts as $name => $configure) {
            $part = new Part();
            $part->setName(self::PREFIX.$name);
            $part->setCategory($category);
            $configure($part);
            $this->entityManager->persist($part);
        }
        $this->entityManager->flush();
    }

    /**
     * Applies the constraint to a query over the parts created by createParts() and returns the names (without prefix) of the matching parts, sorted.
     * @param  bool  $groupBy  Group by part (all columns), which is needed for constraints using HAVING
     * @param  string[]  $leftJoins  Map of alias => association path of additional left joins (e.g. ['lot' => 'part.partLots'])
     * @return list<string>
     */
    protected function matchingParts(FilterInterface $constraint, bool $groupBy = false, array $leftJoins = []): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('part.name')
            ->from(Part::class, 'part')
            ->where('part.name LIKE :__prefix')
            ->setParameter('__prefix', self::PREFIX.'%')
            ->orderBy('part.name');

        foreach ($leftJoins as $alias => $join) {
            $qb->leftJoin($join, $alias);
        }

        if ($groupBy) {
            //Group by the whole entity (like PartsDataTable does), so that all part columns can be used in HAVING
            //clauses. MySQL rejects columns in HAVING, which are neither selected nor grouped by.
            $qb->groupBy('part');
        }

        $constraint->apply($qb);

        return array_map(static fn(string $name): string => substr($name, strlen(self::PREFIX)),
            array_column($qb->getQuery()->getArrayResult(), 'name'));
    }
}
