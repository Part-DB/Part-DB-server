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

use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\EntityListeners\TagAssignmentListener;
use App\Services\LogSystem\LogDataApplier;
use App\Services\LogSystem\RevertContext;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagAssignmentListenerTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testExistingTagIsReused(): void
    {
        //The fixtures contain the tag "test"
        $existing = $this->em->getRepository(Tag::class)->findOneBy(['name' => 'test']);
        $this->assertInstanceOf(Tag::class, $existing);
        $tagCount = $this->countTags();

        $part = $this->createPart();
        $part->setTags('TEST, Brand new');
        $this->em->flush();

        $this->assertSame($tagCount + 1, $this->countTags());
        $this->assertTrue($part->getTagEntities()->contains($existing));
        $this->assertSame(['Brand new', 'test'], $part->getTagNames());
    }

    public function testPartsShareANewTagCreatedInTheSameFlush(): void
    {
        $tagCount = $this->countTags();

        $first = $this->createPart();
        $first->setTags('Shared');
        $second = $this->createPart();
        $second->setTags('shared');
        $this->em->flush();

        $this->assertSame($tagCount + 1, $this->countTags());
        $this->assertSame($first->getTagEntities()->first(), $second->getTagEntities()->first());
        $this->assertNotNull($first->getTagEntities()->first()->getID());
    }

    public function testExistingTagWithAnUmlautIsReused(): void
    {
        //Unlike the database functions of SQLite, the key of a name also covers the case of non-ASCII letters
        $existing = new Tag('Über');
        $this->em->persist($existing);
        $this->em->flush();
        $tagCount = $this->countTags();

        $part = $this->createPart();
        $part->setTags('über');
        $this->em->flush();

        $this->assertSame($tagCount, $this->countTags());
        $this->assertCount(1, $part->getTagEntities());
        $this->assertSame($existing, $part->getTagEntities()->first());
    }

    public function testNewTagCreatedOtherwiseIsAssignedInTheSameFlush(): void
    {
        //E.g. created on the admin pages: such a tag is inserted in any case, and other tags may refer to it
        $group = new Tag('Group');
        $child = (new Tag('Child'))->setParent($group);
        $this->em->persist($group);
        $this->em->persist($child);

        $part = $this->createPart();
        $part->setTags('group, CHILD');
        $this->em->flush();

        $this->assertNotNull($group->getID());
        $this->assertSame($group, $child->getParent());
        $this->assertTrue($part->getTagEntities()->contains($group));
        $this->assertTrue($part->getTagEntities()->contains($child));
        $this->assertCount(2, $part->getTagEntities());
    }

    public function testTagsCreatedOtherwiseAreNotReplaced(): void
    {
        //Other entities may refer to such a tag (e.g. its children), so it is not replaced with the existing tag of
        //its name. It is validated to have a unique name instead, and the database rejects duplicates in any case.
        $this->em->persist(new Tag('PART2'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testExistingPartGetsExistingTag(): void
    {
        $part = $this->createPart();
        $this->em->flush();
        $tagCount = $this->countTags();

        $part->setTags('Part2');
        $this->em->flush();
        $this->em->clear();

        $this->assertSame($tagCount, $this->countTags());
        $reloaded = $this->em->find(Part::class, $part->getID());
        $this->assertSame('Part2', $reloaded->getTags());
    }

    public function testRemovingATagKeepsTheTag(): void
    {
        $part = $this->em->find(Part::class, 2);
        $this->assertSame('Part2,test', $part->getTags());
        //Tags created by assigning them are deleted when unused, unless this is turned off (see TagCleanupListener)
        $this->em->getRepository(Tag::class)->findOneBy(['name' => 'Part2'])->setAutoDelete(false);
        $this->em->flush();
        $tagCount = $this->countTags();

        $part->setTags('test');
        $this->em->flush();
        $this->em->clear();

        $this->assertSame('test', $this->em->find(Part::class, 2)->getTags());
        $this->assertSame($tagCount, $this->countTags());
    }

    public function testSortedTagEntitiesAreInTheOrderOfTheTagNames(): void
    {
        $part = $this->createPart();
        $part->setTags('b10, B2, a1');
        $this->em->flush();

        $this->assertSame(['a1', 'B2', 'b10'], $part->getTagNames());
        $this->assertSame(['a1', 'B2', 'b10'], array_map(static fn (Tag $t) => $t->getName(), $part->getSortedTagEntities()));
    }

    public function testChangingOnlyTheTagsIsAnEditOfThePart(): void
    {
        $part = $this->em->find(Part::class, 2);
        $lastModified = $part->getLastModified();

        $part->setTags('test, Brand new');
        $this->em->flush();

        $this->assertNotEquals($lastModified, $part->getLastModified());

        /** @var ElementEditedLogEntry|null $log */
        $log = $this->em->getRepository(ElementEditedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::PART, 'target_id' => 2], ['id' => 'DESC']);
        $this->assertNotNull($log);
        $this->assertSame('Part2,test', $log->getOldData()['tags']);

        //The time travel restores the tags from the log
        self::getContainer()->get(LogDataApplier::class)->apply($part, $log, new RevertContext(false));
        $this->assertSame('Part2,test', $part->getTags());
    }

    public function testUnchangedTagsAreNoEdit(): void
    {
        $part = $this->em->find(Part::class, 2);
        $logCount = $this->em->getRepository(ElementEditedLogEntry::class)->count([]);

        //The same tags, only spelled differently, are no change
        $part->setTags('PART2, Test');
        $this->em->flush();

        $this->assertSame($logCount, $this->em->getRepository(ElementEditedLogEntry::class)->count([]));
    }

    private function createPart(): Part
    {
        $part = new Part();
        $part->setName('Tag test part');
        $part->setCategory($this->em->find(Category::class, 1));
        $this->em->persist($part);

        return $part;
    }

    private function countTags(): int
    {
        return $this->em->getRepository(Tag::class)->count([]);
    }

    public function testCollationKeyIgnoresAccentsOnlyIfRequested(): void
    {
        $cafe = Tag::forAssignment('Cafe');
        $accent = Tag::forAssignment('Café');
        $strasse = Tag::forAssignment('Straße');

        //The database compares the keys without accents on MySQL, so new tags must be unified before they are inserted
        $this->assertSame(TagAssignmentListener::collationKey($cafe, true), TagAssignmentListener::collationKey($accent, true));
        $this->assertSame(TagAssignmentListener::collationKey(Tag::forAssignment('Strasse'), true), TagAssignmentListener::collationKey($strasse, true));
        $this->assertNotSame(TagAssignmentListener::collationKey($cafe, false), TagAssignmentListener::collationKey($accent, false));
        $this->assertNotSame(TagAssignmentListener::collationKey($cafe, true), TagAssignmentListener::collationKey(Tag::forAssignment('Tea'), true));
    }
}
