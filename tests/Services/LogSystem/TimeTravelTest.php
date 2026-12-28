<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Tests\Services\LogSystem;

use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\PriceInformations\Currency;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\ElementUndeleter;
use App\Services\LogSystem\LogDataApplier;
use App\Services\LogSystem\RevertContext;
use App\Services\LogSystem\TimeTravel;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TimeTravelTest extends KernelTestCase
{

    private TimeTravel $service;
    private EntityManagerInterface $em;

    public function setUp(): void
    {
        self::bootKernel();
        $this->service = self::getContainer()->get(TimeTravel::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testUndeleteEntity(): void
    {
        $undeletedCategory = self::getContainer()->get(ElementUndeleter::class)->undeleteWithChildren(Category::class, 100)->getUndeleted(Category::class, 100);

        $this->assertInstanceOf(Category::class, $undeletedCategory);
        $this->assertSame(100, $undeletedCategory->getId());
    }

    public function testApplyEntry(): void
    {
        $category = new Category();
        //Fake an ID
        $reflClass = new \ReflectionClass($category);
        $reflClass->getProperty('id')->setValue($category, 1000);

        $category->setName('Test Category');
        $category->setComment('Test Comment');

        $logEntry = new ElementEditedLogEntry($category);
        $logEntry->setOldData(['name' => 'Old Category', 'comment' => 'Old Comment']);

        self::getContainer()->get(LogDataApplier::class)->apply($category, $logEntry, new RevertContext(false));

        $this->assertSame('Old Category', $category->getName());
        $this->assertSame('Old Comment', $category->getComment());
    }

    public function testRevertEntityToTimestamp(): void
    {
        /** @var Category $category */
        $category = $this->em->find(Category::class, 1);

        $this->service->revertEntityToTimestamp($category, new \DateTime('2022-01-01 00:00:00'));

        //The category with 1 should have the name 'Test' at this timestamp
        $this->assertEquals('Test', $category->getName());
    }

    public function testRevertingAPartRestoresTheNamesOfItsTags(): void
    {
        //Part 2 has the tags "Part2" and "test". "Part2" was renamed after the timestamp, which only the tag's history
        //records, not the part's
        $tag = $this->em->find(Tag::class, 9);
        $this->assertSame('Part2', $tag->getName());
        $this->logRename($tag, 'Before rename');

        $part = $this->em->find(Part::class, 2);
        $this->service->revertEntityToTimestamp($part, new \DateTime('-1 hour'));

        $this->assertSame(['Before rename', 'test'], $this->tagNames($part));
    }

    public function testRevertingAPartRestoresTheNamesOfTagsItDoesNotHaveAnymore(): void
    {
        //The tag "Removed" was removed from part 2 after the timestamp, and renamed before that removal
        $removed = new Tag();
        $removed->setName('Removed');
        $this->em->persist($removed);
        $this->em->flush();
        $this->logRename($removed, 'Before rename');

        $part = $this->em->find(Part::class, 2);
        $partEntry = new ElementEditedLogEntry($part);
        $partEntry->setOldData(['tags' => 'Part2,Removed,test']);
        $this->em->persist($partEntry);
        $this->em->flush();

        $this->service->revertEntityToTimestamp($part, new \DateTime('-1 hour'));

        $this->assertSame(['Before rename', 'Part2', 'test'], $this->tagNames($part));
    }

    private function logRename(Tag $tag, string $oldName): void
    {
        $entry = new ElementEditedLogEntry($tag);
        $entry->setOldData(['name' => $oldName]);
        $this->em->persist($entry);
        $this->em->flush();
    }

    /**
     * @return string[]
     */
    private function tagNames(Part $part): array
    {
        return array_map(static fn(Tag $tag): string => $tag->getName(), $part->getSortedTagEntities());
    }

    public function testRevertEntityToTimestampSkipsReservations(): void
    {
        //Reservations of planned builds are not historized, so they must not break the history view of a part lot
        $lot = $this->em->find(PartLot::class, 1);
        $this->assertInstanceOf(PartLot::class, $lot);
        $bomEntry = new ProjectBOMEntry();
        $lot->addReservation(new PartLotReservation(new PlannedBuild(), $bomEntry, $lot, 1.0));

        $this->service->revertEntityToTimestamp($lot, new \DateTime('2022-01-01 00:00:00'));

        $this->assertCount(1, $lot->getReservations());
    }

    /**
     * Logs an edit of the element with the given old data, and applies it.
     */
    private function applyOldData(AbstractDBElement $element, array $oldData): void
    {
        $entry = new ElementEditedLogEntry($element);
        $entry->setOldData($oldData);
        self::getContainer()->get(LogDataApplier::class)->apply($element, $entry, new RevertContext(false));
    }

    public function testRevertUserWithApiTokens(): void
    {
        $user = $this->em->getRepository(ApiToken::class)->findOneBy([])->getUser();
        $tokens = $user->getApiTokens()->count();
        $this->assertGreaterThan(0, $tokens);

        $this->service->revertEntityToTimestamp($user, new \DateTime('2022-01-01 00:00:00'));

        $this->assertCount($tokens, $user->getApiTokens());
    }

    public function testRevertElementWithAlternativeNames(): void
    {
        $category = new Category();
        $category->setName('With alternative names');
        $category->setAlternativeNames(['Alternative']);
        $this->em->persist($category);
        $this->em->flush();

        $this->service->revertEntityToTimestamp($category, new \DateTime('2022-01-01 00:00:00'));

        $this->assertSame(['Alternative'], $category->getAlternativeNames());
    }

    public function testApplyEntryRestoresEmptyDecimal(): void
    {
        $currency = $this->em->getRepository(Currency::class)->findOneBy([]);
        $currency->setExchangeRate(BigDecimal::of('1.5'));

        $this->applyOldData($currency, ['exchange_rate' => null]);

        $this->assertNull($currency->getExchangeRate());
    }

    public function testApplyEntryRestoresEmptyAssociation(): void
    {
        $lot = $this->em->find(PartLot::class, 1);
        $lot->setOwner($this->em->getRepository(User::class)->findOneBy(['name' => 'user']));
        $part = $lot->getPart();

        //The part of a lot must not be empty
        $this->applyOldData($lot, ['owner' => null, 'part' => null]);

        $this->assertNull($lot->getOwner());
        $this->assertSame($part, $lot->getPart());
    }

    public function testApplyEntryClearsAssociationToDeletedElement(): void
    {
        $lot = $this->em->find(PartLot::class, 1);
        $lot->setOwner($this->em->getRepository(User::class)->findOneBy(['name' => 'user']));

        $this->applyOldData($lot, ['owner' => ['@id' => 999999]]);

        $this->assertNull($lot->getOwner());
    }

    public function testChangesOfTheSameSecondAreRevertedInOrder(): void
    {
        $category = (new Category())->setName('Current');
        $this->em->persist($category);
        $this->em->flush();

        $timestamp = new \DateTimeImmutable('-1 hour');
        foreach (['First', 'Second', 'Third'] as $name) {
            $entry = new ElementEditedLogEntry($category);
            $entry->setOldData(['name' => $name])->setTimestamp($timestamp);
            $this->em->persist($entry);
            $this->em->flush();
        }

        $this->service->revertEntityToTimestamp($category, new \DateTimeImmutable('-2 hours'));

        $this->assertSame('First', $category->getName());
    }

    public function testLargeCollectionsAreReverted(): void
    {
        $part = (new Part())->setName('Part');
        $part->setCategory($this->em->find(Category::class, 1));
        for ($i = 0; $i < 11; $i++) {
            $part->addPartLot((new PartLot())->setDescription('Old'));
        }
        $this->em->persist($part);
        $this->em->flush();
        $this->em->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :timestamp WHERE l.target_type = :type')
            ->setParameter('timestamp', new \DateTimeImmutable('-2 hours'), Types::DATETIME_IMMUTABLE)
            ->setParameter('type', LogTargetType::PART_LOT)
            ->execute();
        foreach ($part->getPartLots() as $lot) {
            $lot->setDescription('New');
        }
        $this->em->flush();

        $this->service->revertEntityToTimestamp($part, new \DateTimeImmutable('-1 hour'));

        $this->assertSame(array_fill(0, 11, 'Old'), $part->getPartLots()->map(static fn(PartLot $lot): string => $lot->getDescription())->toArray());
    }
}
