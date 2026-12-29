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
use App\Entity\PriceInformations\Currency;
use Doctrine\DBAL\Platforms\SQLitePlatform;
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

    /**
     * The fixtures rely on the IDs starting at 1 again, otherwise they can not be loaded a second time.
     */
    public function testAutoIncrementIsResetOnSQLite(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('This test is only relevant for SQLite');
        }

        //Only purge the currencies, and leave all other tables alone
        $excluded = array_values(array_diff($connection->createSchemaManager()->listTableNames(), ['currencies']));
        $excluded = array_map(static fn (string $name): string => trim($name, '"`'), $excluded);
        $other = $connection->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'parts'");
        $this->assertNotFalse($connection->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'currencies'"));

        $currency = $em->getRepository(Currency::class)->findOneBy([]);
        $this->assertNotNull($currency);

        (new ResetAutoIncrementORMPurger($em, $excluded))->purge();

        //Otherwise new entities with the same ID would collide with the deleted ones
        $this->assertFalse($em->contains($currency));

        $this->assertFalse($connection->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'currencies'"));
        //The sequences of excluded tables must be kept
        $this->assertSame($other, $connection->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'parts'"));
    }
}
