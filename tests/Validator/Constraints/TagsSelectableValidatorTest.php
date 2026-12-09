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

namespace App\Tests\Validator\Constraints;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class TagsSelectableValidatorTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->validator = self::getContainer()->get(ValidatorInterface::class);

        $tag = new Tag('selectable-group');
        $tag->setNotSelectable(true);
        $this->em->persist($tag);
        $this->em->flush();
    }

    private function createPart(): Part
    {
        $part = new Part();
        $part->setName('Selectable tag test');
        $part->setCategory($this->em->find(Category::class, 1));

        return $part;
    }

    /**
     * @return string[] The paths of the violations
     */
    private function violationPaths(Part $part): array
    {
        $paths = [];
        foreach ($this->validator->validate($part) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    public function testNewlyAssignedNotSelectableTagIsRejected(): void
    {
        $part = $this->createPart();
        //The name of the tag is found case-insensitively
        $part->setTags('SMD, Selectable-Group');

        $this->assertSame(['tags'], $this->violationPaths($part));
    }

    public function testSelectableTagsAreAccepted(): void
    {
        $part = $this->createPart();
        $part->setTags('SMD, test');

        $this->assertSame([], $this->violationPaths($part));
    }

    public function testNotSelectableTagWhichWasAssignedBeforeIsKept(): void
    {
        $part = $this->createPart();
        $this->em->persist($part);
        //Saving does not validate, as if the tag was marked as not selectable after it was assigned
        $part->setTags('selectable-group');
        $this->em->flush();
        $this->em->clear();

        $part = $this->em->find(Part::class, $part->getID());
        $this->assertSame([], $this->violationPaths($part));

        //But adding it to another part is not possible
        $other = $this->createPart();
        $other->setTags('selectable-group');
        $this->assertSame(['tags'], $this->violationPaths($other));
    }
}
