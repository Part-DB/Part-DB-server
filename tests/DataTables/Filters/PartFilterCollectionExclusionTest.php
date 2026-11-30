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

namespace App\Tests\DataTables\Filters;

use App\DataTables\Filters\Constraints\EntityConstraint;
use App\DataTables\Filters\PartFilter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Services\Trees\NodesListBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tests that negated filters on to-many relations of parts ("is not X") exclude parts having *any* element matching X,
 * instead of only the rows of the join. See issue #578.
 */
final class PartFilterCollectionExclusionTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private PartFilter $filter;
    private Category $category;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->filter = new PartFilter(self::getContainer()->get(NodesListBuilder::class));

        $this->category = new Category();
        $this->category->setName('Filter test category');
        $this->em->persist($this->category);
    }

    private function createPart(string $name): Part
    {
        $part = new Part();
        $part->setName($name);
        $part->setCategory($this->category);
        $this->em->persist($part);

        return $part;
    }

    private function addLot(Part $part, StorageLocation $location): void
    {
        $lot = new PartLot();
        $lot->setStorageLocation($location);
        $part->addPartLot($lot);
    }

    private function addToProject(Part $part, Project $project): void
    {
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(1);
        $project->addBomEntry($entry);
    }

    private function createStorageLocation(string $name, ?StorageLocation $parent = null): StorageLocation
    {
        $location = new StorageLocation();
        $location->setName($name);
        $location->setParent($parent);
        $this->em->persist($location);

        return $location;
    }

    private function createProject(string $name): Project
    {
        $project = new Project();
        $project->setName($name);
        $this->em->persist($project);

        return $project;
    }

    /**
     * Applies the given constraint to a query over the given parts (in the same way as the PartsDataTable does) and
     * returns the names of the matching parts.
     * @param  Part[]  $parts
     * @return string[]
     */
    private function getFilteredPartNames(EntityConstraint $constraint, array $parts): array
    {
        $this->em->flush();

        $qb = $this->em->createQueryBuilder()
            ->select('part')
            ->from(Part::class, 'part')
            ->leftJoin('part.partLots', '_partLots')
            ->leftJoin('part.project_bom_entries', '_projectBomEntries')
            ->where('part IN (:parts)')
            ->setParameter('parts', $parts)
            ->groupBy('part')
            ->orderBy('part.name');

        $constraint->apply($qb);

        return array_map(static fn(Part $part) => $part->getName(), $qb->getQuery()->getResult());
    }

    public function testProjectNotEqual(): void
    {
        $projectA = $this->createProject('Project A');
        $projectB = $this->createProject('Project B');

        //The example from issue #578
        $part1 = $this->createPart('Part 1');
        $this->addToProject($part1, $projectA);
        $this->addToProject($part1, $projectB);
        $part2 = $this->createPart('Part 2');
        $this->addToProject($part2, $projectA);
        $part3 = $this->createPart('Part 3');
        $this->addToProject($part3, $projectB);
        $part4 = $this->createPart('Part 4');

        //Also add a BOM entry without a part, which must not remove all results ("x NOT IN (NULL)" is never true)
        $nonPartEntry = new ProjectBOMEntry();
        $nonPartEntry->setName('Non-part entry');
        $nonPartEntry->setQuantity(1);
        $projectA->addBomEntry($nonPartEntry);

        $this->filter->project->setOperator('!=');
        $this->filter->project->setValue($projectA);

        $this->assertSame(['Part 3', 'Part 4'],
            $this->getFilteredPartNames($this->filter->project, [$part1, $part2, $part3, $part4]));
    }

    public function testProjectEqualIsUnchanged(): void
    {
        $projectA = $this->createProject('Project A');
        $projectB = $this->createProject('Project B');

        $part1 = $this->createPart('Part 1');
        $this->addToProject($part1, $projectA);
        $this->addToProject($part1, $projectB);
        $part2 = $this->createPart('Part 2');
        $this->addToProject($part2, $projectB);

        $this->filter->project->setOperator('=');
        $this->filter->project->setValue($projectA);

        $this->assertSame(['Part 1'], $this->getFilteredPartNames($this->filter->project, [$part1, $part2]));
    }

    public function testStorageLocationNotEqual(): void
    {
        $drawer1 = $this->createStorageLocation('Drawer 1');
        $drawer2 = $this->createStorageLocation('Drawer 2');

        $part1 = $this->createPart('Part 1');
        $this->addLot($part1, $drawer1);
        $this->addLot($part1, $drawer2);
        $part2 = $this->createPart('Part 2');
        $this->addLot($part2, $drawer2);
        $part3 = $this->createPart('Part 3');

        $this->filter->storelocation->setOperator('!=');
        $this->filter->storelocation->setValue($drawer1);

        $this->assertSame(['Part 2', 'Part 3'],
            $this->getFilteredPartNames($this->filter->storelocation, [$part1, $part2, $part3]));
    }

    public function testStorageLocationExcludingChildren(): void
    {
        $shelf = $this->createStorageLocation('Shelf');
        $box = $this->createStorageLocation('Box', $shelf);
        $other = $this->createStorageLocation('Other');

        $part1 = $this->createPart('Part 1');
        $this->addLot($part1, $box);
        $this->addLot($part1, $other);
        $part2 = $this->createPart('Part 2');
        $this->addLot($part2, $shelf);
        $part3 = $this->createPart('Part 3');
        $this->addLot($part3, $other);

        //Flush before applying, so that the children of the shelf are known to the tree builder
        $this->em->flush();

        $this->filter->storelocation->setOperator('EXCLUDING_CHILDREN');
        $this->filter->storelocation->setValue($shelf);

        $this->assertSame(['Part 3'],
            $this->getFilteredPartNames($this->filter->storelocation, [$part1, $part2, $part3]));
    }
}
