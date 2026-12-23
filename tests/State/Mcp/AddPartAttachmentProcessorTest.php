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

namespace App\Tests\State\Mcp;

use ApiPlatform\Metadata\Post;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\UserAttachment;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\Mcp\DTO\AddPartAttachmentInput;
use App\Services\Attachments\AttachmentPathResolver;
use App\Settings\AISettings\McpSettings;
use App\Settings\SystemSettings\AttachmentsSettings;
use App\State\Mcp\AddPartAttachmentProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Covers the add_part_attachment MCP tool. The actual file handling (downloading, size limits, sanitizing) is
 * done by AttachmentSubmitHandler and covered by its own tests, so only the wiring is tested here.
 */
class AddPartAttachmentProcessorTest extends WebTestCase
{
    //1x1 transparent PNG
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private McpSettings $mcpSettings;
    private AttachmentType $type;
    private Part $part;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        $admin = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $this->client->loginUser($admin);

        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->mcpSettings = self::getContainer()->get(McpSettings::class);
        $this->mcpSettings->editingEnabled = true;

        $type = $this->em->find(AttachmentType::class, 1);
        self::assertNotNull($type);
        $this->type = $type;

        $category = $this->em->getRepository(Category::class)->findOneBy(['name' => 'Node 1']);
        self::assertNotNull($category);

        $this->part = new Part();
        $this->part->setName('MCP Attachment Test Part');
        $this->part->setCategory($category);
        $this->em->persist($this->part);
        $this->em->flush();
    }

    private function process(AddPartAttachmentInput $input): mixed
    {
        /** @var AddPartAttachmentProcessor $processor */
        $processor = self::getContainer()->get(AddPartAttachmentProcessor::class);

        return $processor->process($input, new Post());
    }

    private function assertErrorResult(mixed $result, string $messageContains): void
    {
        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertTrue($result->isError);
        self::assertInstanceOf(TextContent::class, $result->content[0]);
        self::assertStringContainsString($messageContains, $result->content[0]->text);
    }

    public function testAddsExternalUrlAttachmentAndUsesItAsMainPicture(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/images/photo.jpg',
        ));

        self::assertInstanceOf(Part::class, $result);
        self::assertCount(1, $result->getAttachments());
        $attachment = $result->getAttachments()->first();
        self::assertSame('photo.jpg', $attachment->getName());
        self::assertSame('https://example.com/images/photo.jpg', $attachment->getExternalPath());
        self::assertFalse($attachment->hasInternal());
        self::assertNotNull($attachment->getID());
        self::assertSame($attachment, $result->getMasterPictureAttachment());
    }

    public function testAddsBase64AttachmentAsInternalFile(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            data: self::PNG_BASE64,
            filename: 'pixel.png',
            name: 'Photo',
        ));

        self::assertInstanceOf(Part::class, $result);
        $attachment = $result->getAttachments()->first();
        self::assertSame('Photo', $attachment->getName());
        self::assertTrue($attachment->hasInternal());
        self::assertTrue($attachment->isPicture());
    }

    public function testSetAsMainPictureReplacesExistingMainPicture(): void
    {
        $first = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/small_t.jpg',
        ));
        self::assertInstanceOf(Part::class, $first);

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/large.jpg',
            setAsMainPicture: true,
        ));

        self::assertInstanceOf(Part::class, $result);
        self::assertSame('large.jpg', $result->getMasterPictureAttachment()?->getName());
    }

    public function testRejectsSetAsMainPictureForNonPicture(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/datasheet.pdf',
            setAsMainPicture: true,
        ));

        $this->assertErrorResult($result, 'not a picture');
    }

    public function testRejectedMainPictureDoesNotLeaveUploadedFileBehind(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            data: base64_encode('%PDF-1.4 not really a pdf'),
            filename: 'datasheet.pdf',
            name: 'MCP orphan check',
            setAsMainPicture: true,
        ));

        $this->assertErrorResult($result, 'not a picture');

        $mediaPath = self::getContainer()->get(AttachmentPathResolver::class)->getMediaPath();
        $leftovers = (new Finder())->files()->in($mediaPath)->name('mcporphancheck-*');
        self::assertCount(0, $leftovers);
    }

    public function testEmptyDataIsIgnoredWhenUrlIsGiven(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/photo.jpg',
            data: '',
        ));

        self::assertInstanceOf(Part::class, $result);
        $attachment = $result->getAttachments()->first();
        self::assertSame('https://example.com/photo.jpg', $attachment->getExternalPath());
        self::assertFalse($attachment->hasInternal());
    }

    public function testRejectsAttachmentTypeNotAllowedForParts(): void
    {
        $userOnlyType = new AttachmentType();
        $userOnlyType->setName('MCP user-only type');
        $userOnlyType->setAllowedTargets([UserAttachment::class]);
        $this->em->persist($userOnlyType);
        $this->em->flush();

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $userOnlyType->getID(),
            url: 'https://example.com/photo.jpg',
        ));

        $this->assertErrorResult($result, 'can not be used for part attachments');
    }

    public function testRejectsUnsafeUrlScheme(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'javascript:alert(1)',
            name: 'Evil',
        ));

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertTrue($result->isError);
    }

    public function testReportsDisabledDownloads(): void
    {
        self::getContainer()->get(AttachmentsSettings::class)->allowDownloads = false;

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/photo.jpg',
            download: true,
        ));

        $this->assertErrorResult($result, 'not allowed');
    }

    public function testThrowsNotFoundForUnknownPart(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: 999999999,
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/photo.jpg',
        ));

        $this->assertErrorResult($result, 'not found');
    }

    public function testThrowsNotFoundForUnknownAttachmentType(): void
    {
        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: 999999999,
            url: 'https://example.com/photo.jpg',
        ));

        $this->assertErrorResult($result, 'not found');
    }

    public function testDeniesAccessForUserWithoutEditPermission(): void
    {
        $noreadUser = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['name' => 'noread']);
        self::assertNotNull($noreadUser);
        $this->client->loginUser($noreadUser);

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/photo.jpg',
        ));

        $this->assertErrorResult($result, 'not allowed');
    }

    public function testDeniesAccessWhenEditingToolsDisabled(): void
    {
        $this->mcpSettings->editingEnabled = false;

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            url: 'https://example.com/photo.jpg',
        ));

        $this->assertErrorResult($result, 'Editing via MCP tools is disabled');
    }

    #[DataProvider('invalidSourceProvider')]
    public function testInputRequiresExactlyOneSource(AddPartAttachmentInput $input): void
    {
        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($input);

        self::assertGreaterThan(0, count($violations));
    }

    public static function invalidSourceProvider(): iterable
    {
        yield 'neither' => [new AddPartAttachmentInput(partId: 1, attachmentTypeId: 1)];
        yield 'both' => [new AddPartAttachmentInput(partId: 1, attachmentTypeId: 1, url: 'https://example.com/a.jpg', data: 'AAAA', filename: 'a.jpg')];
        yield 'data without filename' => [new AddPartAttachmentInput(partId: 1, attachmentTypeId: 1, data: 'AAAA')];
    }

    public static function disallowedFileProvider(): \Generator
    {
        yield 'other extension' => ['photo.png'];
        yield 'without extension' => ['datasheet'];
        yield 'without filename' => [null];
    }

    #[DataProvider('disallowedFileProvider')]
    public function testRejectsDataNotAllowedByTheFileTypeFilter(?string $filename): void
    {
        $this->type->setFiletypeFilter('.pdf');
        $this->em->flush();

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            data: self::PNG_BASE64,
            filename: $filename,
        ));

        $this->assertErrorResult($result, 'does not allow this file type');
    }

    public function testAcceptsDataAllowedByTheFileTypeFilter(): void
    {
        $this->type->setFiletypeFilter('.pdf,.png');
        $this->em->flush();

        $result = $this->process(new AddPartAttachmentInput(
            partId: $this->part->getID(),
            attachmentTypeId: $this->type->getID(),
            data: self::PNG_BASE64,
            filename: 'Photo.PNG',
        ));

        self::assertInstanceOf(Part::class, $result);
        self::assertTrue($result->getAttachments()->first()->hasInternal());
    }
}
