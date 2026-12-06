<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\EntityListeners;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagCleanupListenerTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTagCreatedByAssignmentIsDeletedWhenUnused(): void
    {
        $part = $this->createPart();
        $part->setTags('cleanup-a');
        $this->em->flush();

        $tag = $this->findTag('cleanup-a');
        $this->assertInstanceOf(Tag::class, $tag);
        $this->assertTrue($tag->isAutoDelete());

        $part->setTags('');
        $this->em->flush();

        $this->assertNull($this->findTag('cleanup-a'));
    }

    public function testTagStaysWhileAnotherPartUsesIt(): void
    {
        $first = $this->createPart();
        $first->setTags('cleanup-shared');
        $second = $this->createPart();
        $second->setTags('cleanup-shared');
        $this->em->flush();

        $first->setTags('');
        $this->em->flush();
        $this->assertNotNull($this->findTag('cleanup-shared'));

        $second->setTags('');
        $this->em->flush();
        $this->assertNull($this->findTag('cleanup-shared'));
    }

    public function testTagIsDeletedWithItsLastPart(): void
    {
        $part = $this->createPart();
        $part->setTags('cleanup-deleted');
        $this->em->flush();
        $this->assertNotNull($this->findTag('cleanup-deleted'));

        $this->em->remove($part);
        $this->em->flush();

        $this->assertNull($this->findTag('cleanup-deleted'));
    }

    public function testTagWithoutTheFlagIsKept(): void
    {
        //Tags created otherwise, e.g. on the admin pages, are created with the plain constructor
        $tag = new Tag('cleanup-kept');
        $this->assertFalse($tag->isAutoDelete());
        $this->assertTrue(Tag::forAssignment('cleanup-assigned')->isAutoDelete());
        $this->em->persist($tag);
        $part = $this->createPart();
        $part->setTags('cleanup-kept');
        $this->em->flush();

        $part->setTags('');
        $this->em->flush();

        $this->assertNotNull($this->findTag('cleanup-kept'));
    }

    public function testTagWhichIsAParentIsKept(): void
    {
        $part = $this->createPart();
        $part->setTags('cleanup-parent');
        $this->em->flush();
        $parent = $this->findTag('cleanup-parent');
        $this->em->persist((new Tag('cleanup-child'))->setParent($parent));
        $this->em->flush();

        $part->setTags('');
        $this->em->flush();

        $this->assertNotNull($this->findTag('cleanup-parent'));
    }

    public function testCloneOfAPersistedTagIsKept(): void
    {
        $part = $this->createPart();
        $part->setTags('cleanup-original');
        $this->em->flush();
        $original = $this->findTag('cleanup-original');
        $this->assertTrue($original->isAutoDelete());

        $this->assertFalse((clone $original)->isAutoDelete());
    }

    private function findTag(string $name): ?Tag
    {
        return $this->em->getRepository(Tag::class)->findOneBy(['name' => $name]);
    }

    private function createPart(): Part
    {
        $part = new Part();
        $part->setName('Tag cleanup test part');
        $part->setCategory($this->em->find(Category::class, 1));
        $this->em->persist($part);

        return $part;
    }
}
