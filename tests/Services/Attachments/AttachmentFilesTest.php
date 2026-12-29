<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Services\Attachments;

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Part;
use App\Services\Attachments\AttachmentManager;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Services\Attachments\AttachmentURLGenerator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Tests the handling of the files of attachments on the disk.
 */
#[Group('DB')]
final class AttachmentFilesTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private AttachmentSubmitHandler $handler;
    private AttachmentManager $manager;

    /** @var PartAttachment[] */
    private array $attachments = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->handler = self::getContainer()->get(AttachmentSubmitHandler::class);
        $this->manager = self::getContainer()->get(AttachmentManager::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->attachments as $attachment) {
            $path = $this->manager->toAbsoluteInternalFilePath($attachment);
            if ($path !== null) {
                (new Filesystem())->remove($path);
            }
        }
        parent::tearDown();
    }

    private function createAttachment(string $name, string $filename = 'file.txt', string $content = 'content'): PartAttachment
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'partdb');
        file_put_contents($path, $content);

        $this->attachments[] = $attachment = (new PartAttachment())->setName($name);
        $attachment->setAttachmentType($this->em->getRepository(AttachmentType::class)->findOneBy([]));
        $this->em->find(Part::class, 1)->addAttachment($attachment);
        $this->handler->handleUpload($attachment, new AttachmentUpload(file: new UploadedFile($path, $filename, test: true)));
        $this->em->persist($attachment);
        $this->em->flush();

        return $attachment;
    }

    public function testFileUsedByOtherAttachmentsIsKeptOnPrivacyChange(): void
    {
        $attachment = $this->createAttachment('shared');
        $public_path = $this->manager->toAbsoluteInternalFilePath($attachment);

        $this->attachments[] = $clone = clone $attachment;
        $this->em->find(Part::class, 2)->addAttachment($clone);
        $this->em->persist($clone);
        $this->em->flush();

        $this->handler->handleUpload($attachment, new AttachmentUpload(file: null, private: true));
        $this->em->flush();

        self::assertTrue($attachment->isSecure());
        self::assertTrue($this->manager->isInternalFileExisting($attachment));
        self::assertFalse($clone->isSecure());
        self::assertSame($public_path, $this->manager->toAbsoluteInternalFilePath($clone));

        //The last attachment, which uses the file, moves it
        $this->handler->handleUpload($clone, new AttachmentUpload(file: null, private: true));
        $this->em->flush();
        self::assertTrue($this->manager->isInternalFileExisting($clone));
        self::assertFileDoesNotExist($public_path);
    }

    public static function longNameProvider(): \Iterator
    {
        yield [str_repeat('a', 255), 'file.txt'];
        yield [str_repeat('ß', 255), 'file.txt'];
        yield ['name', 'file.'.str_repeat('x', 240)];
    }

    #[DataProvider('longNameProvider')]
    public function testLongNamesCanBeStored(string $name, string $filename): void
    {
        $attachment = $this->createAttachment($name, $filename);

        self::assertTrue($this->manager->isInternalFileExisting($attachment));
        self::assertSame($name, $attachment->getName());
        self::assertSame($filename, $attachment->getFilename());
    }

    public function testHumanFileSize(): void
    {
        foreach ([5 => '5 B', 999 => '999 B', 1500 => '1.50 kB', 2_000_000 => '2.00 MB'] as $size => $expected) {
            $attachment = $this->createAttachment('size '.$size, content: str_repeat('x', $size));
            self::assertSame(str_replace(' ', "\u{00A0}", $expected), $this->manager->getHumanFileSize($attachment));
        }
    }

    public function testIconsAreShownWithoutThumbnail(): void
    {
        $generator = self::getContainer()->get(AttachmentURLGenerator::class);

        //GD can not read these files
        self::assertStringEndsWith('.ico', (string) $generator->getThumbnailURL($this->createAttachment('icon', 'icon.ico')));
        self::assertStringNotContainsString('/cache/', (string) $generator->getThumbnailURL($this->createAttachment('icon 2', 'icon.ico')));
        self::assertStringContainsString('/cache/', (string) $generator->getThumbnailURL($this->createAttachment('picture', 'picture.png')));
    }
}
