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

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Regression tests for GHSA-9mm5-qx45-47h4: Reverting an element must not revert the users and groups associated with it,
 * and the history view of an element must not be able to change anything.
 */
#[TestGroup('slow')]
#[TestGroup('DB')]
final class TimeTravelPrivilegeEscalationTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $targetId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function login(string $name): void
    {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['name' => $name]));
    }

    /**
     * Creates an element owned by a former admin, who was demoted and disabled after the element was created.
     * The element itself is edited after the demotion, too.
     */
    private function createElementOwnedByFormerAdmin(StorageLocation|PartLot $element): void
    {
        $em = $this->em();
        $lastLogId = $this->lastLogId();

        //Use own groups, so that no users of the fixtures are associated with the target
        $privileged = new Group();
        $privileged->setName('privileged');
        $em->persist($privileged);
        $unprivileged = new Group();
        $unprivileged->setName('unprivileged');
        $em->persist($unprivileged);

        $target = new User();
        $target->setName('former_admin');
        $target->setPassword('invalid');
        $target->setGroup($privileged);
        $em->persist($target);

        if ($element instanceof PartLot) {
            $em->find(Part::class, 1)->addPartLot($element);
        } else {
            $element->setName('Shelf');
        }
        $element->setComment('Old comment');
        $em->persist($element);
        $em->flush();
        $this->backdateLogEntriesAfter($lastLogId, '-2 hours');

        $target->setGroup($unprivileged);
        $target->setDisabled(true);
        $em->flush();

        $element->setOwner($target);
        $element->setComment('New comment');
        $em->flush();

        $this->targetId = $target->getID();
        //The first request uses the same entity manager, so ensure that it starts with a clean state
        $em->clear();
    }

    private function lastLogId(): int
    {
        return (int) $this->em()->createQuery('SELECT MAX(l.id) FROM '.AbstractLogEntry::class.' l')->getSingleScalarResult();
    }

    /**
     * Changes the timestamp of all log entries newer than the given ID.
     */
    private function backdateLogEntriesAfter(int $id, string $modifier): void
    {
        $this->em()->createQuery('UPDATE '.AbstractLogEntry::class.' l SET l.timestamp = :timestamp WHERE l.id > :id')
            ->setParameter('timestamp', new \DateTimeImmutable($modifier), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)
            ->execute();
    }

    /**
     * Returns the ID of the oldest log entry of the given type for the given element.
     *
     * @param class-string<ElementCreatedLogEntry|ElementEditedLogEntry> $type
     */
    private function logEntryId(string $type, string $class, int $id): int
    {
        $entry = $this->em()->getRepository($type)->findOneBy([
            'target_type' => LogTargetType::fromElementClass($class),
            'target_id' => $id,
        ], ['id' => 'ASC']);
        self::assertNotNull($entry);

        return $entry->getID();
    }

    private function revert(int $logId): void
    {
        $crawler = $this->client->request('GET', "/en/log/$logId/details");
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action$="/log/undo"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/en/log/undo', ['revert' => $logId, '_token' => $token, 'redirect_back' => '/en/']);
    }

    private function assertTarget(string $group, bool $disabled): void
    {
        $this->em()->clear();
        $target = $this->em()->find(User::class, $this->targetId);
        self::assertSame($group, $target->getGroup()?->getName());
        self::assertSame($disabled, $target->isDisabled());
    }

    public static function elementProvider(): \Iterator
    {
        yield 'storage location' => [StorageLocation::class];
        yield 'part lot' => [PartLot::class];
    }

    /**
     * @param class-string<StorageLocation|PartLot> $class
     */
    #[DataProvider('elementProvider')]
    public function testRevertingAnElementDoesNotRevertItsOwner(string $class): void
    {
        $element = new $class();
        $this->createElementOwnedByFormerAdmin($element);
        $logId = $this->logEntryId(ElementCreatedLogEntry::class, $class, $element->getID());

        $this->login('user');
        $this->revert($logId);

        self::assertResponseRedirects();
        $this->assertTarget('unprivileged', true);
        //The element itself must still be reverted. Part lots are removed from their part, when reverted to their creation
        if ($class === StorageLocation::class) {
            self::assertSame('Old comment', $this->em()->find($class, $element->getID())->getComment());
        }
    }

    public static function categoryPermissionProvider(): \Iterator
    {
        //May the user revert categories => the expected name of the category after reverting the part
        yield 'without permission' => [false, 'Renamed category'];
        yield 'with permission' => [true, 'Original category'];
    }

    /**
     * Reverting a part must only revert the associated elements, which the user is allowed to revert.
     */
    #[DataProvider('categoryPermissionProvider')]
    public function testRevertingAPartRespectsPermissionsOfAssociatedElements(bool $allowed, string $expectedName): void
    {
        $em = $this->em();
        $lastLogId = $this->lastLogId();

        $category = (new Category())->setName('Original category');
        $em->persist($category);
        $part = (new Part())->setName('Part')->setCategory($category);
        $attachment = (new PartAttachment())->setName('Original attachment')->setURL('https://example.com/a.pdf');
        $attachment->setAttachmentType($em->find(AttachmentType::class, 1));
        $part->addAttachment($attachment);
        $em->persist($part);
        $em->flush();
        $this->backdateLogEntriesAfter($lastLogId, '-2 hours');

        $category->setName('Renamed category');
        $attachment->setName('Renamed attachment');
        $part->setComment('New comment');

        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setPermissionValue('parts', 'revert_element', true);
        $user->getPermissions()->setPermissionValue('parts', 'show_history', true);
        $user->getPermissions()->setPermissionValue('system', 'show_logs', true);
        $user->getPermissions()->setPermissionValue('categories', 'revert_element', $allowed);
        $em->flush();

        [$categoryId, $attachmentId] = [$category->getID(), $attachment->getID()];
        $logId = $this->logEntryId(ElementCreatedLogEntry::class, Part::class, $part->getID());
        $em->clear();

        $this->login('user');
        $this->revert($logId);

        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame($expectedName, $this->em()->find(Category::class, $categoryId)->getName());
        //Attachments belong to the part, so they are reverted together with it
        self::assertSame('Original attachment', $this->em()->find(PartAttachment::class, $attachmentId)->getName());
    }

    public static function submitProvider(): \Iterator
    {
        yield 'form' => [[], 403];
        //The history table is the only thing that may be posted, but this must not allow to submit the form either
        yield 'form with other table name' => [['_dt' => 'other'], 200];
        yield 'form with history table' => [['_dt' => 'dt'], 200];
    }

    #[DataProvider('submitProvider')]
    public function testHistoryViewCanNotBeSubmitted(array $extra, int $status): void
    {
        $element = new StorageLocation();
        $this->createElementOwnedByFormerAdmin($element);
        $timestamp = time() - 3600;

        $this->login('user');
        $this->client->request('POST', "/en/store_location/{$element->getID()}/edit/$timestamp",
            ['storelocation_admin_form' => ['save' => '']] + $extra);

        self::assertResponseStatusCodeSame($status);
        $this->assertTarget('unprivileged', true);
        //The storage location itself must not be reverted either
        self::assertSame('New comment', $this->em()->find(StorageLocation::class, $element->getID())->getComment());
    }

    public function testHistoryViewIsStillReadable(): void
    {
        $element = new StorageLocation();
        $this->createElementOwnedByFormerAdmin($element);
        $timestamp = time() - 3600;

        $this->login('admin');
        $groupId = $this->em()->getRepository(Group::class)->findOneBy(['name' => 'unprivileged'])->getID();
        foreach (["store_location/{$element->getID()}", "user/{$this->targetId}", "group/{$groupId}"] as $path) {
            $this->client->request('GET', "/en/$path/edit/$timestamp");
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('button[name="permission_preset"]');
        }
        $this->assertTarget('unprivileged', true);
    }

    public function testAdminCanStillRevertUserDirectly(): void
    {
        $this->createElementOwnedByFormerAdmin(new StorageLocation());
        $logId = $this->logEntryId(ElementEditedLogEntry::class, User::class, $this->targetId);

        $this->login('admin');
        $this->revert($logId);

        self::assertResponseRedirects();
        $this->assertTarget('privileged', false);
    }
}
