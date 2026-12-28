<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Services\LogSystem;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\Parameters\CategoryParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\EventUndoMode;
use App\Services\LogSystem\UndoPermissionChecker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[Group("DB")]
final class UndoPermissionCheckerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private UndoPermissionChecker $service;

    /** @var array<string, AbstractDBElement> */
    private array $elements;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->service = self::getContainer()->get(UndoPermissionChecker::class);

        $category = (new Category())->setName('Category')->addParameter($parameter = (new CategoryParameter())->setName('Parameter'));
        $attachment = (new PartAttachment())->setName('Attachment')->setURL('https://example.com/a.pdf')
            ->setAttachmentType($this->em->find(AttachmentType::class, 1));
        $part = (new Part())->setName('Part')->setCategory($category)->addAttachment($attachment);
        $bom_entry = (new ProjectBOMEntry())->setPart($part)->setQuantity(1);
        $project = (new Project())->setName('Project')->addBomEntry($bom_entry);
        $this->elements = ['category' => $category, 'parameter' => $parameter, 'attachment' => $attachment, 'part' => $part,
            'bom_entry' => $bom_entry, 'project' => $project];
        $this->em->persist($category);
        $this->em->persist($part);
        $this->em->persist($project);
        $this->em->flush();
    }

    /**
     * @param  string[]  $allowed The permissions, that allow the user to revert elements
     */
    private function login(array $allowed): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['name' => 'user']);
        foreach (['parts', 'categories', 'projects'] as $permission) {
            $user->getPermissions()->setPermissionValue($permission, 'revert_element', in_array($permission, $allowed, true));
        }
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * The permission that is needed to undo an edit.
     */
    public static function editProvider(): \Iterator
    {
        yield ['part', 'parts'];
        yield ['project', 'projects'];
        yield ['parameter', 'categories'];
        yield ['attachment', 'parts'];
        yield ['bom_entry', 'projects'];
    }

    #[DataProvider('editProvider')]
    public function testEdits(string $element, string $needed): void
    {
        $log = new ElementEditedLogEntry($this->elements[$element]);
        foreach (['parts', 'categories', 'projects'] as $permission) {
            $this->login([$permission]);
            foreach (EventUndoMode::cases() as $mode) {
                self::assertSame($permission === $needed, $this->service->canUndo($log, $mode), $permission);
            }
            self::assertSame($permission === $needed, $this->service->canUndoWithRequest($log, null), $permission);
            self::assertSame($permission === $needed, $this->service->canRevertAssociated($this->elements[$element]), $permission);
        }
    }

    public function testRemovalOfBOMEntryLoggedForThePart(): void
    {
        $log = new CollectionElementDeleted($this->elements['part'], 'project_bom_entries', $this->elements['bom_entry']);

        $this->login(['parts']);
        self::assertFalse($this->service->canUndo($log, EventUndoMode::UNDO));
        self::assertTrue($this->service->canUndo($log, EventUndoMode::REVERT));
        $this->login(['projects']);
        self::assertFalse($this->service->canUndo($log, EventUndoMode::UNDO));
        $this->login(['parts', 'projects']);
        self::assertTrue($this->service->canUndo($log, EventUndoMode::UNDO));
    }

    /**
     * The owner of a deleted attachment is unknown, so it can only be restored via the entry of its owner.
     */
    public function testDeletedAttachmentCanNotBeUndoneAlone(): void
    {
        $attachment = $this->elements['attachment'];
        $logs = [new ElementDeletedLogEntry($attachment), new ElementEditedLogEntry($attachment)];
        $collection_log = new CollectionElementDeleted($this->elements['part'], 'attachments', $attachment);
        $this->em->remove($attachment);
        $this->em->flush();
        $this->login(['parts', 'categories', 'projects']);

        foreach ($logs as $log) {
            self::assertFalse($this->service->canUndo($log, EventUndoMode::UNDO));
            self::assertFalse($this->service->canUndo($log, EventUndoMode::REVERT));
        }
        self::assertTrue($this->service->canUndo($collection_log, EventUndoMode::UNDO));
    }

    /**
     * The type of a deleted attachment or parameter is only known from the element it was removed from.
     */
    #[DataProvider('deletedProvider')]
    public function testDeletedElements(string $element, string $owner, string $permission): void
    {
        $logs = [new ElementDeletedLogEntry($this->elements[$element]), new ElementEditedLogEntry($this->elements[$element])];
        $owner = $this->elements[$owner]::class;
        $this->em->remove($this->elements[$element]);
        $this->em->flush();

        $this->login([$permission]);
        foreach ($logs as $log) {
            self::assertTrue($this->service->canUndoWithRequest($log, $owner));
        }
        $this->login(array_diff(['parts', 'categories', 'projects'], [$permission]));
        foreach ($logs as $log) {
            self::assertFalse($this->service->canUndoWithRequest($log, $owner));
        }
        //Without the owner, only the edit can be ignored, as it does not change anything
        self::assertSame([false, true], array_map(fn(AbstractLogEntry $log): bool => $this->service->canUndoWithRequest($log, null), $logs));
    }

    public static function deletedProvider(): \Iterator
    {
        yield ['attachment', 'part', 'parts'];
        yield ['parameter', 'category', 'categories'];
    }
}
