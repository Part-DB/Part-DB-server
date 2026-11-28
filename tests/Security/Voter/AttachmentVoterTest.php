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

namespace App\Tests\Security\Voter;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\AttachmentTypeAttachment;
use App\Entity\Attachments\CategoryAttachment;
use App\Entity\Attachments\CurrencyAttachment;
use App\Entity\Attachments\FootprintAttachment;
use App\Entity\Attachments\GroupAttachment;
use App\Entity\Attachments\LabelAttachment;
use App\Entity\Attachments\ManufacturerAttachment;
use App\Entity\Attachments\MeasurementUnitAttachment;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Attachments\PartCustomStateAttachment;
use App\Entity\Attachments\ProjectAttachment;
use App\Entity\Attachments\StorageLocationAttachment;
use App\Entity\Attachments\SupplierAttachment;
use App\Entity\Attachments\UserAttachment;
use App\Security\Voter\AttachmentVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(AttachmentVoter::class)]
final class AttachmentVoterTest extends AbstractVoterTestCase
{
    /**
     * Attachment class => [permission of the owning element, operation needed for read, operation needed for edit]
     */
    public static function attachmentClassProvider(): \Iterator
    {
        yield [AttachmentTypeAttachment::class, 'attachment_types', 'read', 'edit'];
        yield [CategoryAttachment::class, 'categories', 'read', 'edit'];
        yield [CurrencyAttachment::class, 'currencies', 'read', 'edit'];
        yield [ProjectAttachment::class, 'projects', 'read', 'edit'];
        yield [FootprintAttachment::class, 'footprints', 'read', 'edit'];
        yield [GroupAttachment::class, 'groups', 'read', 'edit'];
        yield [ManufacturerAttachment::class, 'manufacturers', 'read', 'edit'];
        yield [MeasurementUnitAttachment::class, 'measurement_units', 'read', 'edit'];
        yield [PartAttachment::class, 'parts', 'read', 'edit'];
        yield [PartCustomStateAttachment::class, 'part_custom_states', 'read', 'edit'];
        yield [StorageLocationAttachment::class, 'storelocations', 'read', 'edit'];
        yield [SupplierAttachment::class, 'suppliers', 'read', 'edit'];
        yield [UserAttachment::class, 'users', 'read', 'edit_infos'];
        yield [LabelAttachment::class, 'labels', 'read_profiles', 'edit_profiles'];
    }

    /**
     * @param  class-string<Attachment>  $attachmentClass
     */
    private function createAttachmentWithElement(string $attachmentClass): Attachment
    {
        $elementClass = $attachmentClass::ALLOWED_ELEMENT_CLASS;
        $element = new $elementClass();
        $attachment = new $attachmentClass();
        $element->addAttachment($attachment);

        return $attachment;
    }

    #[DataProvider('attachmentClassProvider')]
    public function testObjectDelegatesToOwningElement(string $attachmentClass, string $permission, string $readOp, string $editOp): void
    {
        $attachment = $this->createAttachmentWithElement($attachmentClass);

        $this->loginAs($this->createUser(100, [$permission => [$readOp]]));
        $this->assertGranted('read', $attachment);
        $this->assertGranted('view', $attachment);
        $this->assertDenied('edit', $attachment);
        $this->assertDenied('delete', $attachment);
        $this->assertDenied('create', $attachment);

        //create and delete of an attachment only need edit permission on the owning element
        $this->loginAs($this->createUser(100, [$permission => [$readOp, $editOp]]));
        $this->assertGranted('edit', $attachment);
        $this->assertGranted('delete', $attachment);
        $this->assertGranted('create', $attachment);
    }

    #[DataProvider('attachmentClassProvider')]
    public function testObjectIsDeniedWithoutElementPermission(string $attachmentClass, string $permission): void
    {
        $attachment = $this->createAttachmentWithElement($attachmentClass);

        $user = $this->createUser(100);
        $this->permissionManager->setAllPermissions($user, true);
        $this->permissionManager->setAllOperationsOfPermission($user, $permission, false);
        $this->loginAs($user);

        $this->assertDenied('read', $attachment);
        $this->assertDenied('edit', $attachment);
    }

    public static function attachmentClassStringProvider(): \Iterator
    {
        foreach (self::attachmentClassProvider() as [$class, $permission]) {
            //The class-string branch of the voter does not handle these: LabelAttachment is not mapped at all, and
            //UserAttachment maps "edit" onto the non-existing users.edit operation. Both throw an exception.
            if ($class === LabelAttachment::class || $class === UserAttachment::class) {
                continue;
            }
            yield [$class, $permission];
        }
    }

    #[DataProvider('attachmentClassStringProvider')]
    public function testClassStringUsesElementPermission(string $attachmentClass, string $permission): void
    {
        $this->loginAs($this->createUser(100, [$permission => ['read']]));
        $this->assertGranted('read', $attachmentClass);
        $this->assertDenied('edit', $attachmentClass);
        $this->assertDenied('create', $attachmentClass);
    }

    public function testBaseClassStringFallsBackToPartPermission(): void
    {
        $this->loginAs($this->createUser(100, ['parts' => ['read', 'edit']]));
        $this->assertGranted('read', Attachment::class);
        $this->assertGranted('delete', Attachment::class);

        $this->loginAs($this->createUser(100, ['categories' => true]));
        $this->assertDenied('read', Attachment::class);
    }

    public function testAttachmentWithoutElementIsDenied(): void
    {
        $user = $this->createUser(100);
        $this->permissionManager->setAllPermissions($user, true);
        $this->loginAs($user);

        $this->assertDenied('read', new PartAttachment());
        $this->assertDenied('edit', new PartAttachment());
    }

    public function testShowPrivateUsesAttachmentPermission(): void
    {
        $attachment = $this->createAttachmentWithElement(PartAttachment::class);

        $this->loginAs($this->createUser(100, ['parts' => true]));
        $this->assertDenied('show_private', $attachment);
        $this->assertDenied('show_private', PartAttachment::class);

        //show_private does not depend on the permission of the owning element
        $this->loginAs($this->createUser(100, ['attachments' => ['show_private']]));
        $this->assertGranted('show_private', $attachment);
        $this->assertGranted('show_private', PartAttachment::class);
    }

    public function testShowHistoryDelegatesToElement(): void
    {
        $attachment = $this->createAttachmentWithElement(CategoryAttachment::class);

        $this->loginAs($this->createUser(100, ['categories' => ['read']]));
        $this->assertDenied('show_history', $attachment);

        $this->loginAs($this->createUser(100, ['categories' => ['show_history']]));
        $this->assertGranted('show_history', $attachment);
    }
}
