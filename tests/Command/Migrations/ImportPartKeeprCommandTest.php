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
namespace App\Tests\Command\Migrations;

use App\Entity\Base\AbstractNamedDBElement;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportPartKeeprCommandTest extends KernelTestCase
{
    private const CLASSES = [Category::class, Footprint::class, Manufacturer::class, StorageLocation::class, Supplier::class, Part::class];

    public function testElementsCanBeCreatedAfterImport(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        if ($em->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            //Resetting the auto increment values commits the transaction, so the fixtures would be lost for all other tests
            self::markTestSkipped('The import can not be rolled back on MySQL.');
        }

        //The import changes how IDs are generated for the rest of the process, which would also affect the other tests
        $generators = [];
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            $generators[] = [$metadata, $metadata->generatorType, $metadata->idGenerator];
        }

        try {
            $tester = new CommandTester((new Application(self::$kernel))->find('partdb:migrations:import-partkeepr'));
            $tester->setInputs(['DELETE ALL DATA']);
            $tester->execute(['file' => __DIR__.'/../../assets/partkeepr_import_test.xml']);
            $tester->assertCommandIsSuccessful();
        } finally {
            foreach ($generators as [$metadata, $type, $generator]) {
                $metadata->setIdGeneratorType($type);
                $metadata->setIdGenerator($generator);
            }
        }
        $em->clear();

        foreach (self::CLASSES as $class) {
            $max_id = (int) $em->createQuery("SELECT MAX(e.id) FROM $class e")->getSingleScalarResult();
            $this->assertGreaterThan(0, $max_id, "No $class was imported");

            /** @var AbstractNamedDBElement $element */
            $element = new $class();
            $element->setName('Created after import');
            if ($element instanceof Part) {
                $element->setCategory($em->getRepository(Category::class)->findOneBy([]));
            }
            $em->persist($element);
            $em->flush();

            $this->assertGreaterThan($max_id, $element->getID());
        }
    }
}
