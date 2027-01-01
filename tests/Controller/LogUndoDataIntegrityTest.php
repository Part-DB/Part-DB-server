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

namespace App\Tests\Controller;

use App\Entity\Attachments\PartAttachment;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\StorageLocationAttachment;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\AssociationType;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartAssociation;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\TimeTravel;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Undoing or reverting changes must neither lose nor duplicate data.
 */
#[Group("slow")]
#[Group("DB")]
final class LogUndoDataIntegrityTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function createPart(int $lots = 0): Part
    {
        $part = (new Part())->setName('Original');
        $part->setCategory($this->em()->find(Category::class, 1));
        for ($i = 0; $i < $lots; $i++) {
            $part->addPartLot((new PartLot())->setDescription('Original'));
        }
        $this->em()->persist($part);
        $this->em()->flush();

        return $part;
    }

    /**
     * Runs the operation, and changes the timestamp of the log entries it creates.
     * @template T
     * @param  callable(): T  $operation
     * @return T
     */
    private function at(string $time, callable $operation): mixed
    {
        $lastId = (int) $this->em()->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();
        $result = $operation();
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :timestamp WHERE l.id > :id')
            ->setParameter('timestamp', new \DateTimeImmutable($time), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $lastId)
            ->execute();

        return $result;
    }

    /**
     * Returns the ID of the newest log entry of the given type for the given element.
     * @param  class-string<AbstractLogEntry>  $type
     */
    private function logId(string $type, LogTargetType $target, int $id): int
    {
        $entry = $this->em()->getRepository($type)->findOneBy(['target_type' => $target, 'target_id' => $id], ['id' => 'DESC']);
        self::assertNotNull($entry);

        return $entry->getID();
    }

    /**
     * Sends an undo or revert request, and checks that it shows (only) the given flash message.
     */
    private function submit(string $mode, int $logId, string $type, string $message): void
    {
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $this->client->request('GET', '/en/log/undo', [$mode => $logId, 'redirect_back' => '/en/']);
        //The preview already shows an error, if this is not possible
        if ($this->client->getResponse()->isRedirect()) {
            self::assertSame([$message], $this->client->getRequest()->getSession()->getFlashBag()->get($type));
            $this->em()->clear();

            return;
        }
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action$="/log/undo"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/en/log/undo', [$mode => $logId, '_token' => $token, 'hash' => $crawler->filter('form[action$="/log/undo"] input[name="hash"]')->first()->attr('value'), 'redirect_back' => '/en/']);
        self::assertResponseRedirects();
        self::assertSame([$message], $this->client->getRequest()->getSession()->getFlashBag()->get($type));
        $this->em()->clear();
    }

    /**
     * @return int[]
     */
    private function lotIds(int $partId): array
    {
        $ids = $this->em()->find(Part::class, $partId)->getPartLots()->map(static fn(PartLot $lot): int => $lot->getID())->toArray();
        sort($ids);

        return $ids;
    }

    public function testLongTextsAreRestoredCompletely(): void
    {
        $part = $this->createPart();
        $part->setComment(str_repeat('x', 5000));
        $this->em()->flush();
        $part->setComment('short');
        $this->em()->flush();

        $this->submit('undo', $this->logId(ElementEditedLogEntry::class, LogTargetType::PART, $part->getID()), 'success', 'log.undo.element_change_undone');

        self::assertSame(str_repeat('x', 5000), $this->em()->find(Part::class, $part->getID())->getComment());
    }

    public function testShortenedTextsOfOldEntriesAreNotRestored(): void
    {
        $part = $this->createPart();
        $part->setComment('Complete text');
        $entry = new ElementEditedLogEntry($part);
        $entry->setOldData(['name' => 'Old name', 'comment' => str_repeat('x', 1997).'...']);
        $this->em()->persist($entry);
        $this->em()->flush();

        $this->submit('undo', $entry->getID(), 'warning', 'log.undo.shortened_data');

        $part = $this->em()->find(Part::class, $part->getID());
        self::assertSame('Old name', $part->getName());
        self::assertSame('Complete text', $part->getComment());
    }

    public function testCompleteTextsEndingWithDotsAreRestored(): void
    {
        $part = $this->createPart();
        $part->setComment('Complete text');
        $text = str_repeat('x', 1997).'...';
        $entry = new ElementEditedLogEntry($part);
        $entry->setOldData(['comment' => $text]);
        //New entries note that their old data is complete
        $entry->markOldDataComplete();
        $this->em()->persist($entry);
        $this->em()->flush();

        $this->submit('undo', $entry->getID(), 'success', 'log.undo.element_change_undone');

        self::assertSame($text, $this->em()->find(Part::class, $part->getID())->getComment());
    }

    public static function modeProvider(): \Iterator
    {
        yield 'undo' => ['undo', 'log.undo.element_undelete_success'];
        yield 'revert' => ['revert', 'log.undo.revert_success'];
    }

    #[DataProvider('modeProvider')]
    public function testUndeletedPartKeepsItsChildrenAndTheirIDs(string $mode, string $message): void
    {
        [$part, $orderdetail, $pricedetail] = $this->at('-1 hour', function (): array {
            $part = $this->createPart(2);
            $orderdetail = (new Orderdetail())->setSupplier($this->em()->find(Supplier::class, 1));
            $pricedetail = (new Pricedetail())->setPrice(BigDecimal::of('1.5'));
            $orderdetail->addPricedetail($pricedetail);
            $part->addOrderdetail($orderdetail);
            $this->em()->flush();

            return [$part, $orderdetail, $pricedetail];
        });
        [$partId, $orderdetailId, $pricedetailId] = [$part->getID(), $orderdetail->getID(), $pricedetail->getID()];
        $lotIds = $this->lotIds($partId);
        $this->em()->remove($part);
        $this->em()->flush();

        $this->submit($mode, $this->logId(ElementDeletedLogEntry::class, LogTargetType::PART, $partId), 'success', $message);

        self::assertSame($lotIds, $this->lotIds($partId));
        self::assertSame($partId, $this->em()->find(Orderdetail::class, $orderdetailId)?->getPart()->getID());
        self::assertSame($orderdetailId, $this->em()->find(Pricedetail::class, $pricedetailId)?->getOrderdetail()->getID());

        //New elements must still get their IDs from the database
        $this->em()->clear();
        self::assertGreaterThan($partId, $this->createPart(1)->getID());
    }

    /**
     * Creates a project with a BOM entry for a part, and one without a part, one hour ago.
     * @return array{int, int, int} The IDs of the project and its BOM entries
     */
    private function createProject(): array
    {
        return $this->at('-1 hour', function (): array {
            $with_part = (new ProjectBOMEntry())->setPart($this->em()->find(Part::class, 1))->setQuantity(3)->setMountnames('R1,R2,R3');
            $without_part = (new ProjectBOMEntry())->setName('Screw');
            $without_part->setPrice(BigDecimal::of('0.05'));
            $project = (new Project())->setName('Project')->addBomEntry($with_part)->addBomEntry($without_part);
            $this->em()->persist($project);
            $this->em()->flush();

            return [$project->getID(), $with_part->getID(), $without_part->getID()];
        });
    }

    private function assertBOM(int $project, int $with_part, int $without_part): void
    {
        self::assertCount(2, $this->em()->find(Project::class, $project)->getBomEntries());
        $entry = $this->em()->find(ProjectBOMEntry::class, $with_part);
        self::assertSame($project, $entry?->getProject()->getID());
        self::assertSame([1, 3.0, 'R1,R2,R3'], [$entry->getPart()?->getID(), $entry->getQuantity(), $entry->getMountnames()]);
        $entry = $this->em()->find(ProjectBOMEntry::class, $without_part);
        self::assertSame($project, $entry?->getProject()->getID());
        self::assertSame('Screw', $entry->getName());
        self::assertTrue($entry->getPrice()?->isEqualTo('0.05'));
    }

    #[DataProvider('modeProvider')]
    public function testUndeletedProjectKeepsItsBOM(string $mode, string $message): void
    {
        $ids = $this->createProject();
        $this->em()->remove($this->em()->find(Project::class, $ids[0]));
        $this->em()->flush();

        $this->submit($mode, $this->logId(ElementDeletedLogEntry::class, LogTargetType::PROJECT, $ids[0]), 'success', $message);

        $this->assertBOM(...$ids);
    }

    #[DataProvider('modeProvider')]
    public function testDeletedBOMEntryCanBeUndeleted(string $mode, string $message): void
    {
        $ids = $this->createProject();
        $entry = $this->em()->find(ProjectBOMEntry::class, $ids[1]);
        $this->em()->find(Project::class, $ids[0])->removeBomEntry($entry);
        $this->em()->flush();
        $this->em()->clear();
        self::assertNull($this->em()->find(ProjectBOMEntry::class, $ids[1]));

        $this->submit($mode, $this->logId(CollectionElementDeleted::class, LogTargetType::PROJECT, $ids[0]), 'success', $message);

        $this->assertBOM(...$ids);
    }

    /**
     * @return array{int, int, int} The IDs of the owner, the other part and their association
     */
    private function createAssociatedParts(): array
    {
        return $this->at('-1 hour', function (): array {
            [$owner, $other] = [$this->createPart(), $this->createPart()];
            $association = (new PartAssociation())->setType(AssociationType::SUPERSEDES)->setComment('Comment')->setOther($other);
            $owner->addAssociatedPartsAsOwner($association);
            $this->em()->flush();

            return [$owner->getID(), $other->getID(), $association->getID()];
        });
    }

    private function deletePart(int $id): int
    {
        $this->em()->clear();
        $this->em()->remove($this->em()->find(Part::class, $id));
        $this->em()->flush();

        return $this->logId(ElementDeletedLogEntry::class, LogTargetType::PART, $id);
    }

    private function assertAssociation(int $owner, int $other, int $association): void
    {
        $entity = $this->em()->find(PartAssociation::class, $association);
        self::assertSame([$owner, $other], [$entity?->getOwner()->getID(), $entity?->getOther()->getID()]);
        self::assertSame([AssociationType::SUPERSEDES, 'Comment'], [$entity->getType(), $entity->getComment()]);
    }

    public static function associatedPartProvider(): \Iterator
    {
        foreach (self::modeProvider() as $name => $mode) {
            yield "$name owner" => [0, ...$mode];
            yield "$name other" => [1, ...$mode];
        }
    }

    #[DataProvider('associatedPartProvider')]
    public function testUndeletedPartKeepsItsAssociations(int $part, string $mode, string $message): void
    {
        $ids = $this->createAssociatedParts();
        $logId = $this->deletePart($ids[$part]);
        self::assertNull($this->em()->find(PartAssociation::class, $ids[2]));

        $this->submit($mode, $logId, 'success', $message);

        $this->assertAssociation(...$ids);
    }

    #[DataProvider('modeProvider')]
    public function testAssociationIsSkippedUntilBothPartsExist(string $mode, string $message): void
    {
        $ids = $this->createAssociatedParts();
        //Both parts are deleted at once, like by a bulk action
        $this->em()->clear();
        $this->em()->remove($this->em()->find(Part::class, $ids[0]));
        $this->em()->remove($this->em()->find(Part::class, $ids[1]));
        $this->em()->flush();
        $logs = array_map(fn(int $id): int => $this->logId(ElementDeletedLogEntry::class, LogTargetType::PART, $id), [$ids[0], $ids[1]]);

        $this->submit($mode, $logs[0], 'warning', 'log.undo.elements_skipped');
        self::assertNotNull($this->em()->find(Part::class, $ids[0]));
        self::assertNull($this->em()->find(PartAssociation::class, $ids[2]));

        $this->submit($mode, $logs[1], 'success', $message);
        $this->assertAssociation(...$ids);
    }

    public function testHistoryViewWithDeletedAssociatedPart(): void
    {
        $ids = $this->createAssociatedParts();
        $this->deletePart($ids[1]);
        //Like in a real request, the log entries must be loaded from the database
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $this->client->request('GET', "/en/part/$ids[0]/info/".(time() - 1800));

        self::assertResponseIsSuccessful();
    }

    public function testHistoryViewShowsOldQuantitiesInProjects(): void
    {
        $part = (new Part())->setName('Part')->setCategory($this->em()->find(Category::class, 1));
        $entry = (new ProjectBOMEntry())->setPart($part)->setQuantity(3);
        $project = (new Project())->setName('Project')->addBomEntry($entry);
        $this->em()->persist($part);
        $this->em()->persist($project);
        $this->em()->flush();
        //The part itself is not changed since then
        $time = new \DateTimeImmutable('-1 hour');
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :time')
            ->setParameter('time', $time, 'datetime_immutable')->execute();
        foreach ([Part::class, ProjectBOMEntry::class] as $class) {
            $this->em()->createQuery("UPDATE $class e SET e.lastModified = :time")->setParameter('time', $time, 'datetime_immutable')->execute();
        }
        $this->em()->clear();
        $this->em()->find(ProjectBOMEntry::class, $entry->getID())->setQuantity(8);
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $quantity = fn (string $url): string => $this->client->request('GET', '/en/part/'.$part->getID().'/info'.$url)
            ->filter('#projects table tbody tr td')->eq(3)->text();
        self::assertStringStartsWith('8', $quantity(''));
        self::assertStringStartsWith('3', $quantity('/'.(time() - 1800)));
        //It is only displayed
        $this->em()->clear();
        self::assertSame(8.0, $this->em()->find(ProjectBOMEntry::class, $entry->getID())->getQuantity());
    }

    /**
     * Creates a part that is used by a project, and removes it from the project one hour later.
     * @return array{int, int} The IDs of the part and the removed BOM entry
     */
    private function createPartRemovedFromProject(): array
    {
        $part = (new Part())->setName('Part')->setCategory($this->em()->find(Category::class, 1));
        $this->em()->persist($part);
        $entries = [];
        foreach (['Unchanged', 'Removed'] as $name) {
            $entries[$name] = (new ProjectBOMEntry())->setPart($part)->setQuantity(3);
            $this->em()->persist((new Project())->setName($name)->addBomEntry($entries[$name]));
        }
        $this->em()->flush();
        $time = new \DateTimeImmutable('-1 hour');
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :time')
            ->setParameter('time', $time, 'datetime_immutable')->execute();
        foreach ([Part::class, ProjectBOMEntry::class, Project::class] as $class) {
            $this->em()->createQuery("UPDATE $class e SET e.lastModified = :time")->setParameter('time', $time, 'datetime_immutable')->execute();
        }
        [$part_id, $entry_id] = [$part->getID(), $entries['Removed']->getID()];
        $this->em()->clear();

        //The entry was changed before, so that its last state is not the old one
        $entry = $this->em()->find(ProjectBOMEntry::class, $entry_id)->setQuantity(8);
        $new = (new ProjectBOMEntry())->setPart($this->em()->find(Part::class, $part_id))->setQuantity(1);
        $entry->getProject()->addBomEntry($new);
        $this->em()->flush();
        $entry->getProject()->removeBomEntry($entry)->removeBomEntry($new);
        $this->em()->flush();
        $this->em()->clear();

        return [$part_id, $entry_id];
    }

    public function testHistoryViewShowsFormerProjects(): void
    {
        [$part, $entry] = $this->createPartRemovedFromProject();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $shown = function (string $url) use ($part): array {
            $crawler = $this->client->request('GET', '/en/part/'.$part.'/info'.$url);
            self::assertResponseIsSuccessful();
            $rows = $crawler->filter('#projects table tbody tr')->each(static fn (Crawler $row): string =>
                trim($row->filter('td')->eq(1)->text()).' '.(int) $row->filter('td')->eq(3)->text());
            sort($rows);

            return $rows;
        };
        self::assertSame(['Unchanged 3'], $shown(''));
        self::assertSame(['Removed 3', 'Unchanged 3'], $shown('/'.(time() - 1800)));

        //It is only displayed
        $this->em()->clear();
        self::assertNull($this->em()->find(ProjectBOMEntry::class, $entry));
    }

    /**
     * The projects do not belong to the part, so reverting it must not change them.
     */
    public function testRevertingAPartDoesNotAddItToFormerProjects(): void
    {
        [$part, $entry] = $this->createPartRemovedFromProject();
        $log = $this->em()->getRepository(ElementCreatedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::PART, 'target_id' => $part])->getID();
        $this->em()->find(Part::class, $part)->setName('Changed');
        $this->em()->flush();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $crawler = $this->client->request('GET', '/en/log/undo', ['revert' => $log, 'redirect_back' => '/en/']);
        $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());

        $this->em()->clear();
        self::assertSame('Part', $this->em()->find(Part::class, $part)->getName());
        self::assertNull($this->em()->find(ProjectBOMEntry::class, $entry));
    }

    #[TestWith([true, 200])]
    #[TestWith([false, 403])]
    public function testRestoringABOMEntryViaThePartNeedsProjectPermission(bool $allowed, int $status): void
    {
        [$part, $entry] = $this->createPartRemovedFromProject();
        $log = array_find($this->em()->getRepository(CollectionElementDeleted::class)->findBy(['target_type' => LogTargetType::PART, 'target_id' => $part]),
            static fn (CollectionElementDeleted $log): bool => $log->getDeletedElementID() === $entry);
        self::assertNotNull($log);
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        foreach (['parts' => true, 'projects' => $allowed] as $permission => $value) {
            $user->getPermissions()->setPermissionValue($permission, 'revert_element', $value);
        }
        $user->getPermissions()->setPermissionValue('system', 'show_logs', true);
        $user->getPermissions()->setPermissionValue('parts', 'show_history', true);
        $this->em()->flush();
        $this->client->loginUser($user);

        $this->client->request('GET', '/en/log/undo', ['undo' => $log->getID(), 'redirect_back' => '/en/']);

        self::assertResponseStatusCodeSame($status);

        //The buttons must match what is allowed. Reverting only changes the part itself
        $crawler = $this->client->request('GET', '/en/log/'.$log->getID().'/details');
        self::assertResponseIsSuccessful();
        self::assertCount($allowed ? 0 : 1, $crawler->filter('button[name="undo"][disabled]'));
        self::assertCount(1, $crawler->filter('button[name="revert"]:not([disabled])'));
    }

    /**
     * Attachments and BOM entries have log entries of their own, which can be undone without the rest of the request.
     */
    #[TestWith([PartAttachment::class, 'parts'])]
    #[TestWith([ProjectBOMEntry::class, 'projects'])]
    public function testAttachmentsAndBOMEntriesCanBeUndoneAlone(string $class, string $permission): void
    {
        $part = $this->createPart();
        $element = $class === PartAttachment::class
            ? (new PartAttachment())->setURL('https://example.com/a.pdf')->setAttachmentType($this->em()->find(AttachmentType::class, 1))
            : (new ProjectBOMEntry())->setQuantity(1);
        $element->setName('Old');
        if ($element instanceof ProjectBOMEntry) {
            $this->em()->persist((new Project())->setName('Project')->addBomEntry($element));
        } else {
            $part->addAttachment($element);
        }
        $this->em()->flush();
        $element->setName('New');
        $this->em()->flush();
        $id = $element->getID();
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        foreach (['parts', 'projects'] as $name) {
            $user->getPermissions()->setPermissionValue($name, 'revert_element', $name === $permission);
            $user->getPermissions()->setPermissionValue($name, 'edit', $name === $permission);
        }
        $this->em()->flush();
        $type = LogTargetType::fromElementClass($class);
        $logs = array_map(fn (string $log): int => $this->em()->getRepository($log)
            ->findOneBy(['target_type' => $type, 'target_id' => $id], ['id' => 'DESC'])->getID(), [ElementEditedLogEntry::class, ElementCreatedLogEntry::class]);
        $this->em()->clear();
        $undo = function (int $log): void {
            $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'user']));
            $crawler = $this->client->request('GET', '/en/log/undo', ['undo' => $log, 'redirect_back' => '/en/']);
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());
            self::assertResponseRedirects();
            $this->em()->clear();
        };

        $undo($logs[0]);
        self::assertSame('Old', $this->em()->find($class, $id)->getName());

        //Undoing the creation deletes the element, but not its owner
        $undo($logs[1]);
        self::assertNull($this->em()->find($class, $id));
        self::assertNotNull($this->em()->find(Part::class, $part->getID()));

        //The other permission is not enough
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue($permission, 'revert_element', false);
        $user->getPermissions()->setPermissionValue($permission === 'parts' ? 'projects' : 'parts', 'revert_element', true);
        $this->em()->flush();
        $this->client->loginUser($user);
        $this->client->request('GET', '/en/log/undo', ['undo' => $logs[0]]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testRemovingAPartFromAProjectDoesNotHideItsLastEditor(): void
    {
        [$part] = $this->createPartRemovedFromProject();
        $user = $this->em()->getRepository(User::class)->findOneBy(['name' => 'user']);
        $this->em()->createQuery('UPDATE '.ElementCreatedLogEntry::class.' l SET l.user = :user WHERE l.target_type = :type AND l.target_id = :id')
            ->execute(['user' => $user, 'type' => LogTargetType::PART, 'id' => $part]);

        self::assertSame($user, $this->em()->getRepository(AbstractLogEntry::class)->getLastEditingUser($this->em()->find(Part::class, $part)));
    }

    /**
     * The log entries for the creation of the restored elements need their IDs, and are therefore saved after them.
     */
    #[TestWith(['undo'])]
    #[TestWith(['revert'])]
    public function testNothingIsRestoredIfTheLogCanNotBeSaved(string $mode): void
    {
        $part = (new Part())->setName('Part')->setCategory($this->em()->find(Category::class, 1));
        $this->em()->persist($part);
        $this->em()->flush();
        $id = $part->getID();
        $this->em()->remove($part);
        $this->em()->flush();
        $log = $this->em()->getRepository(ElementDeletedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::PART, 'target_id' => $id])->getID();
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $this->client->request('GET', '/en/log/undo', [$mode => $log, 'redirect_back' => '/en/']);
        $form = $crawler->filter('form[action$="/log/undo"] button')->form();

        $listener = new class () {
            public bool $called = false;

            public function onFlush(OnFlushEventArgs $event): void
            {
                foreach ($event->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if ($entity instanceof ElementCreatedLogEntry) {
                        $this->called = true;
                        throw new \RuntimeException('Log can not be saved');
                    }
                }
            }
        };
        //Otherwise the request would use another entity manager without the listener
        $this->client->disableReboot();
        $connection = $this->em()->getConnection();
        $this->em()->getEventManager()->addEventListener(Events::onFlush, $listener);
        $this->client->submit($form);
        $this->em()->getEventManager()->removeEventListener(Events::onFlush, $listener);

        self::assertTrue($listener->called);
        self::assertResponseStatusCodeSame(500);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM parts WHERE id = ?', [$id]));
    }

    public function testRevertOfPartWithManyParameters(): void
    {
        $part = (new Part())->setName('Part')->setCategory($this->em()->find(Category::class, 1));
        for ($i = 0; $i < 15; $i++) {
            $part->addParameter((new PartParameter())->setName('Parameter '.$i)->setValueText('Old'));
        }
        $this->em()->persist($part);
        $this->em()->flush();
        $id = $part->getID();
        $values = function () use ($id): array {
            $this->em()->clear();
            $result = [];
            foreach ($this->em()->find(Part::class, $id)->getParameters() as $parameter) {
                $result[$parameter->getID()] = [$parameter->getName(), $parameter->getValueText()];
            }
            ksort($result);

            return $result;
        };
        $before = $values();
        //The state before a timestamp is restored, which only has a precision of one second
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :time')
            ->setParameter('time', new \DateTimeImmutable('-1 hour'), 'datetime_immutable')->execute();

        //Change all parameters, and replace one of them by another one with the same name
        $part = $this->em()->find(Part::class, $id);
        $part->setComment('Changed');
        foreach ($part->getParameters()->toArray() as $parameter) {
            $parameter->setValueText('New');
        }
        //The first one is changed and removed at once, so its new value never existed in the database
        $part->removeParameter($part->getParameters()->first());
        $part->addParameter((new PartParameter())->setName('Parameter 0')->setValueText('Replaced'));
        $part->addParameter((new PartParameter())->setName('Added'));
        $this->em()->flush();
        self::assertNotSame($before, $values());

        $log = $this->em()->getRepository(ElementEditedLogEntry::class)
            ->findOneBy(['target_type' => LogTargetType::PART, 'target_id' => $id], ['id' => 'DESC'])->getID();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $this->client->request('GET', '/en/log/undo', ['revert' => $log, 'redirect_back' => '/en/']);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action$="/log/undo"] button')->form());

        self::assertSame($before, $values());
    }

    #[TestWith([10, false])]
    #[TestWith([11, true])]
    public function testHistoryViewShowsHintIfProjectsAreNotReverted(int $count, bool $hint): void
    {
        $part = (new Part())->setName('Part')->setCategory($this->em()->find(Category::class, 1));
        $this->em()->persist($part);
        for ($i = 0; $i < $count; $i++) {
            $project = (new Project())->setName('Project '.$i);
            $project->addBomEntry((new ProjectBOMEntry())->setPart($part)->setQuantity(1));
            $this->em()->persist($project);
        }
        $this->em()->flush();
        $id = $part->getID();
        $this->em()->clear();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));

        $crawler = $this->client->request('GET', "/en/part/$id/info/".(time() - 1800));
        self::assertResponseIsSuccessful();
        self::assertSame($hint, str_contains($crawler->text(), 'this list shows their current state'));

        $crawler = $this->client->request('GET', "/en/part/$id/info");
        self::assertStringNotContainsString('this list shows their current state', $crawler->text());
    }

    public function testChildrenDeletedBeforeThePartAreNotUndeleted(): void
    {
        $part = $this->at('-2 hours', fn(): Part => $this->createPart(2));
        [$deleted, $kept] = $this->lotIds($part->getID());
        $this->at('-1 hour', function () use ($deleted): void {
            $this->em()->remove($this->em()->find(PartLot::class, $deleted));
            $this->em()->flush();
        });
        $partId = $part->getID();
        $this->em()->clear();
        $this->em()->remove($this->em()->find(Part::class, $partId));
        $this->em()->flush();

        $this->submit('undo', $this->logId(ElementDeletedLogEntry::class, LogTargetType::PART, $partId), 'success', 'log.undo.element_undelete_success');

        self::assertSame([$kept], $this->lotIds($partId));
    }

    public function testRevertKeepsUndeletedLots(): void
    {
        $part = $this->at('-5 hours', fn(): Part => $this->createPart(1));
        $partId = $part->getID();
        $lotIds = $this->lotIds($partId);
        $this->at('-4 hours', function () use ($part): void {
            $part->setName('Changed');
            $this->em()->flush();
        });
        $edit = $this->logId(ElementEditedLogEntry::class, LogTargetType::PART, $partId);
        $this->at('-3 hours', function () use ($part): void {
            $this->em()->remove($part->getPartLots()->first());
            $this->em()->flush();
        });
        $this->at('-1 hour', fn() => $this->submit('undo', $this->logId(CollectionElementDeleted::class, LogTargetType::PART, $partId), 'success', 'log.undo.element_undelete_success'));
        self::assertSame($lotIds, $this->lotIds($partId));

        //The lot existed at this time, even though it was created again afterwards
        $this->submit('revert', $edit, 'success', 'log.undo.revert_success');

        self::assertSame($lotIds, $this->lotIds($partId));
        self::assertSame('Original', $this->em()->find(Part::class, $partId)->getName());
    }

    public function testElementsReachedMultipleTimesAreNotDuplicated(): void
    {
        [$part, $location, $attachment] = $this->at('-3 hours', function (): array {
            $attachment = (new StorageLocationAttachment())->setName('Attachment')->setURL('https://example.com/a.pdf');
            $attachment->setAttachmentType($this->em()->find(AttachmentType::class, 1));
            $location = (new StorageLocation())->setName('Location');
            $location->addAttachment($attachment);
            $this->em()->persist($location);
            $part = $this->createPart(2);
            foreach ($part->getPartLots() as $lot) {
                $lot->setStorageLocation($location);
            }
            $this->em()->flush();

            return [$part, $location, $attachment];
        });
        $attachmentId = $attachment->getID();
        $this->at('-1 hour', function () use ($part): void {
            $part->setName('Changed');
            $this->em()->flush();
        });
        $location->removeAttachment($attachment);
        $this->em()->remove($attachment);
        foreach ($part->getPartLots() as $lot) {
            $lot->setDescription('Changed');
        }
        $this->em()->flush();

        $partId = $part->getID();
        $edit = $this->logId(ElementEditedLogEntry::class, LogTargetType::PART, $partId);

        //The history view shows the old state of the location too, but only once per element
        $this->em()->clear();
        $part = $this->em()->find(Part::class, $partId);
        $this->client->getContainer()->get(TimeTravel::class)->revertEntityToTimestamp($part, new \DateTimeImmutable('-2 hours'));
        $attachments = $part->getPartLots()->first()->getStorageLocation()->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame($attachmentId, $attachments->first()->getID());

        //Reverting the part must not change the location, as it is used by other parts too
        $this->submit('revert', $edit, 'success', 'log.undo.revert_success');
        self::assertCount(0, $this->em()->find(StorageLocation::class, $location->getID())->getAttachments());
        self::assertSame('Original', $this->em()->find(Part::class, $partId)->getName());
    }

    public function testRevertOfSingleLotKeepsMovedStock(): void
    {
        [, $origin, $target] = $this->moveStock(4);
        foreach ([$origin, $target] as $lot) {
            $this->submit('revert', $this->logId(ElementEditedLogEntry::class, LogTargetType::PART_LOT, $lot), 'warning', 'log.undo.stock_kept');
            $this->assertStock(6, 4, $origin, $target);
        }
    }

    public function testRevertOfPartRevertsMovedStockOfAllLots(): void
    {
        [$part, $origin, $target] = $this->moveStock(4);
        $entry = new ElementEditedLogEntry($this->em()->find(Part::class, $part));
        $entry->setOldData(['name' => 'Old']);
        $this->em()->persist($entry->setTimestamp(new \DateTimeImmutable('-30 minutes')));
        $this->em()->flush();

        $this->submit('revert', $entry->getID(), 'success', 'log.undo.revert_success');

        $this->assertStock(10, 0, $origin, $target);
    }

    /**
     * Creates a part with 10 pieces in the first lot, and moves some of them to the second one.
     * @return array{int, int, int} The IDs of the part and its lots
     */
    private function moveStock(float $amount, bool $delete = false): array
    {
        $part = $this->at('-1 hour', function (): Part {
            $part = $this->createPart(2);
            $part->getPartLots()->first()->setAmount(10);
            $this->em()->flush();

            return $part;
        });
        [$origin, $target] = $part->getPartLots()->toArray();
        $ids = [$part->getID(), $origin->getID(), $target->getID()];
        $this->client->getContainer()->get(PartLotWithdrawAddHelper::class)->move($origin, $target, $amount, delete_lot_if_empty: $delete);
        $this->em()->flush();

        return $ids;
    }

    private function assertStock(float $origin, float $target, int $originId, int $targetId): void
    {
        self::assertEqualsWithDelta($origin, $this->em()->find(PartLot::class, $originId)?->getAmount(), 0.001);
        self::assertEqualsWithDelta($target, $this->em()->find(PartLot::class, $targetId)?->getAmount(), 0.001);
    }

    public static function lotProvider(): \Iterator
    {
        yield 'origin' => [1];
        yield 'target' => [2];
    }

    #[DataProvider('lotProvider')]
    public function testUndoStockMoveChangesBothLots(int $lot): void
    {
        $ids = $this->moveStock(4);

        $this->submit('undo', $this->logId(ElementEditedLogEntry::class, LogTargetType::PART_LOT, $ids[$lot]), 'success', 'log.undo.element_change_undone');

        $this->assertStock(10, 0, $ids[1], $ids[2]);
    }

    public function testUndoStockMoveIsRejectedIfStockWasUsed(): void
    {
        [, $origin, $target] = $this->moveStock(4);
        $logId = $this->logId(ElementEditedLogEntry::class, LogTargetType::PART_LOT, $origin);
        $this->em()->find(PartLot::class, $target)->setAmount(1);
        $this->em()->flush();

        $this->submit('undo', $logId, 'error', 'log.undo.stock_move_not_possible');

        $this->assertStock(6, 1, $origin, $target);
    }

    public function testUndoStockMoveThatDeletedTheOrigin(): void
    {
        [$part, $origin, $target] = $this->moveStock(10, true);
        self::assertSame([$target], $this->lotIds($part));

        $this->submit('undo', $this->logId(ElementDeletedLogEntry::class, LogTargetType::PART_LOT, $origin), 'success', 'log.undo.element_undelete_success');

        $this->assertStock(10, 0, $origin, $target);
    }

    public function testInvalidTimestampsAreRejected(): void
    {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => 'admin']));
        foreach (['/en/part/1/info/', '/en/category/1/edit/'] as $url) {
            foreach (['invalid', (string) (time() + 86400)] as $timestamp) {
                $this->client->request('GET', $url.$timestamp);
                self::assertResponseStatusCodeSame(400);
            }
        }
    }
}
