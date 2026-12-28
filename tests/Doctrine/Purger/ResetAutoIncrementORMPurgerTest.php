<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Doctrine\Purger;

use App\Doctrine\Purger\ResetAutoIncrementORMPurger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ResetAutoIncrementORMPurgerTest extends KernelTestCase
{
    /**
     * Doctrine returns the classes in the order in which they were loaded, which must not influence the result.
     * This also fails if new entities reference each other in a way that can not be purged.
     */
    public function testReferencingTablesArePurgedFirst(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $classes = array_values(array_filter(
            $em->getMetadataFactory()->getAllMetadata(),
            static fn ($class): bool => !$class->isMappedSuperclass && !$class->isEmbeddedClass
        ));

        //References that the database does not resolve on its own
        $references = [];
        foreach ($classes as $class) {
            foreach ($class->associationMappings as $mapping) {
                if (!$mapping instanceof ToOneOwningSideMapping) {
                    continue;
                }
                $target = $em->getClassMetadata($mapping->targetEntity)->getTableName();
                if ($mapping->joinColumns[0]->onDelete === null && $class->getTableName() !== $target) {
                    $references[] = [$class->getTableName(), $target];
                }
            }
        }
        $this->assertNotEmpty($references);

        $purger = new ResetAutoIncrementORMPurger($em);
        $method = new \ReflectionMethod($purger, 'getCommitOrder');
        $randomizer = new \Random\Randomizer(new \Random\Engine\Mt19937(1));

        for ($i = 0; $i < 25; $i++) {
            $positions = [];
            //The tables are purged in reverse order
            foreach (array_reverse($method->invoke($purger, $em, $randomizer->shuffleArray($classes))) as $class) {
                if (!$class->isInheritanceTypeSingleTable() || $class->name === $class->rootEntityName) {
                    $positions[$class->getTableName()] = count($positions);
                }
            }
            foreach ($references as [$table, $target]) {
                $this->assertLessThan($positions[$target], $positions[$table], "$table must be purged before $target");
            }
        }
    }
}
