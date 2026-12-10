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
namespace App\Tests\Services\Parts;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Part;
use App\Exceptions\AttachmentDownloadException;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Services\Parts\PartsTableActionHandler;
use App\Settings\SystemSettings\AttachmentsSettings;
use App\Tests\SettingsTestHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Translation\TranslatableMessage;

final class PartsTableActionHandlerDownloadTest extends TestCase
{
    /** @var list<Attachment> The attachments handleUpload() was called with */
    private array $downloaded = [];

    private function createHandler(bool $allowDownloads = true, ?\Closure $onUpload = null): PartsTableActionHandler
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);

        $submitHandler = $this->createMock(AttachmentSubmitHandler::class);
        $submitHandler->method('handleUpload')->willReturnCallback(
            function (Attachment $attachment, ?AttachmentUpload $upload) use ($onUpload): Attachment {
                $this->assertNotNull($upload);
                $this->assertTrue($upload->downloadUrl);
                //Keep the public/private state of the attachment
                $this->assertNull($upload->private);
                $this->downloaded[] = $attachment;
                if ($onUpload !== null) {
                    $onUpload($attachment);
                }
                return $attachment;
            }
        );

        $settings = SettingsTestHelper::createSettingsDummy(AttachmentsSettings::class);
        $settings->allowDownloads = $allowDownloads;

        return new PartsTableActionHandler(
            $this->createStub(EntityManagerInterface::class),
            $security,
            $this->createStub(UrlGeneratorInterface::class),
            $submitHandler,
            $settings,
        );
    }

    private function createAttachmentType(int $id): AttachmentType
    {
        $type = new AttachmentType();
        $reflection = new \ReflectionProperty($type, 'id');
        $reflection->setValue($type, $id);
        return $type;
    }

    private function createAttachment(Part $part, string $name, AttachmentType $type, ?string $url, ?string $internalPath = null): PartAttachment
    {
        $attachment = new PartAttachment();
        $attachment->setName($name);
        $attachment->setAttachmentType($type);
        $attachment->setExternalPath($url);
        $attachment->setInternalPath($internalPath);
        $part->addAttachment($attachment);
        return $attachment;
    }

    public function testDownloadsOnlyExternalOnlyAttachmentsOfAllTypes(): void
    {
        $images = $this->createAttachmentType(1);
        $datasheets = $this->createAttachmentType(2);

        $part = new Part();
        $image = $this->createAttachment($part, 'image', $images, 'https://example.com/image.png');
        $datasheet = $this->createAttachment($part, 'datasheet', $datasheets, 'https://example.com/datasheet.pdf');
        //Already downloaded and local only attachments are skipped
        $this->createAttachment($part, 'downloaded', $images, 'https://example.com/other.png', '%MEDIA%/part/other.png');
        $this->createAttachment($part, 'local', $images, null, '%MEDIA%/part/local.png');

        $errors = [];
        $result = $this->createHandler()->handleAction('download_external_attachments', [$part], null, null, $errors);

        $this->assertNull($result);
        $this->assertSame([], $errors);
        $this->assertSame([$image, $datasheet], $this->downloaded);
    }

    public function testDownloadsOnlyAttachmentsOfGivenType(): void
    {
        $images = $this->createAttachmentType(1);
        $datasheets = $this->createAttachmentType(2);

        $part1 = new Part();
        $image1 = $this->createAttachment($part1, 'image', $images, 'https://example.com/image1.png');
        $this->createAttachment($part1, 'datasheet', $datasheets, 'https://example.com/datasheet.pdf');
        $part2 = new Part();
        $image2 = $this->createAttachment($part2, 'image', $images, 'https://example.com/image2.png');

        $this->createHandler()->handleAction('download_external_attachments', [$part1, $part2], 1);

        $this->assertSame([$image1, $image2], $this->downloaded);
    }

    public function testFailedDownloadsAreReportedAndOthersContinue(): void
    {
        $images = $this->createAttachmentType(1);

        $part = new Part();
        $this->createAttachment($part, 'broken', $images, 'https://example.com/broken.png');
        $working = $this->createAttachment($part, 'working', $images, 'https://example.com/working.png');

        $handler = $this->createHandler(onUpload: static function (Attachment $attachment): void {
            if ($attachment->getName() === 'broken') {
                throw new AttachmentDownloadException('Status code: 404');
            }
        });

        $errors = [];
        $handler->handleAction('download_external_attachments', [$part], null, null, $errors);

        $this->assertCount(2, $this->downloaded);
        $this->assertSame($working, $this->downloaded[1]);
        $this->assertCount(1, $errors);
        $this->assertSame($part, $errors[0]['part']);
        $this->assertInstanceOf(TranslatableMessage::class, $errors[0]['message']);
        $this->assertSame('part_list.action.download_external_attachments.error', $errors[0]['message']->getMessage());
        $this->assertSame(['%attachment%' => 'broken', '%message%' => 'Status code: 404'], $errors[0]['message']->getParameters());
    }

    public function testStorageErrorsAreReportedAndOthersContinue(): void
    {
        $images = $this->createAttachmentType(1);

        $part1 = new Part();
        $this->createAttachment($part1, 'unstorable', $images, 'https://example.com/unstorable.png');
        $part2 = new Part();
        $working = $this->createAttachment($part2, 'working', $images, 'https://example.com/working.png');

        $handler = $this->createHandler(onUpload: static function (Attachment $attachment): void {
            if ($attachment->getName() === 'unstorable') {
                throw new IOException('Failed to rename file');
            }
        });

        $errors = [];
        $handler->handleAction('download_external_attachments', [$part1, $part2], null, null, $errors);

        $this->assertSame($working, $this->downloaded[1]);
        $this->assertCount(1, $errors);
        $this->assertSame($part1, $errors[0]['part']);
        $this->assertSame(['%attachment%' => 'unstorable', '%message%' => 'Failed to rename file'], $errors[0]['message']->getParameters());
    }

    public function testDeniedWhenDownloadsAreDisabled(): void
    {
        $part = new Part();
        $this->createAttachment($part, 'image', $this->createAttachmentType(1), 'https://example.com/image.png');

        $this->expectException(AccessDeniedException::class);
        try {
            $this->createHandler(allowDownloads: false)->handleAction('download_external_attachments', [$part], null);
        } finally {
            $this->assertSame([], $this->downloaded);
        }
    }
}
