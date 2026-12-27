<?php

declare(strict_types=1);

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

namespace App\Tests\Repository;

use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Repository\PartRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PartRepositoryLoadTagsTest extends KernelTestCase
{
    public function testLoadsTheTagsAndTheirParentsOfAllPartsInOneQuery(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $em->find(Part::class, 1)->setTags('Load tags child, Load tags other');
        $em->find(Part::class, 3)->setTags('Load tags other');
        $em->flush();
        $parent = (new Tag())->setName('Load tags parent');
        $em->persist($parent);
        $em->getRepository(Tag::class)->findOneBy(['name' => 'Load tags child'])->setParent($parent);
        $em->flush();
        $em->clear();

        $parts = [$em->find(Part::class, 1), null, $em->find(Part::class, 2), $em->find(Part::class, 3)];
        foreach ([0, 2, 3] as $i) {
            $this->assertInstanceOf(PersistentCollection::class, $parts[$i]->getTagEntities());
            $this->assertFalse($parts[$i]->getTagEntities()->isInitialized());
        }

        /** @var PartRepository $repository */
        $repository = $em->getRepository(Part::class);
        $repository->loadTags($parts);

        foreach ([0, 2, 3] as $i) {
            $this->assertTrue($parts[$i]->getTagEntities()->isInitialized(), sprintf('Tags of part %d not loaded', $i));
        }
        $names = static fn (Part $part): array => array_map(static fn (Tag $tag): string => $tag->getName(), $part->getSortedTagEntities());
        $this->assertSame(['Load tags child', 'Load tags other'], $names($parts[0]));
        $this->assertSame(['Part2', 'test'], $names($parts[2])); //From the fixtures
        $this->assertSame(['Load tags other'], $names($parts[3]));

        //The parent (which gives the color) is loaded as well
        $child = $parts[0]->getSortedTagEntities()[0];
        $loadedParent = $child->getParent();
        $this->assertInstanceOf(Tag::class, $loadedParent);
        $this->assertFalse($em->getUnitOfWork()->isUninitializedObject($loadedParent), 'The parent tag should be loaded');
        $this->assertSame('Load tags parent', $loadedParent->getName());
    }

    public function testIgnoresAnEmptyList(): void
    {
        self::bootKernel();
        /** @var PartRepository $repository */
        $repository = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Part::class);

        $repository->loadTags([null]);
        $repository->loadTags([]);
        $this->addToAssertionCount(1);
    }
}
