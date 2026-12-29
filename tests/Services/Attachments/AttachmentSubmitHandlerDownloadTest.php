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
namespace App\Tests\Services\Attachments;

use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Part;
use App\Exceptions\AttachmentDownloadException;
use App\Services\Attachments\AttachmentPathResolver;
use App\Services\Attachments\AttachmentReverseSearch;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Services\Attachments\FileTypeFilterTools;
use App\Services\Attachments\SVGSanitizer;
use App\Services\EntitySystem\EntityConfigRegistry;
use App\Services\InfoProviderSystem\UploadedDocumentStorage;
use App\Settings\SystemSettings\AttachmentsSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\MimeTypesInterface;

/**
 * Tests that failed downloads of attachment URLs are reported as AttachmentDownloadException and leave no files behind.
 */
final class AttachmentSubmitHandlerDownloadTest extends KernelTestCase
{
    /** An ID that is not used by the fixtures, so the attachment folder of the fake part belongs to this test only */
    private const PART_ID = 987654;

    private string $folder;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->folder = $this->createHandler(new MockHttpClient())->generateAttachmentPath($this->createAttachment());
        (new Filesystem())->remove($this->folder);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
        parent::tearDown();
    }

    private function createHandler(MockHttpClient $httpClient): AttachmentSubmitHandler
    {
        $container = static::getContainer();
        $settings = $container->get(AttachmentsSettings::class);
        $settings->allowDownloads = true;

        return new AttachmentSubmitHandler(
            $container->get(AttachmentPathResolver::class),
            $httpClient,
            $container->get(MimeTypesInterface::class),
            $container->get(FileTypeFilterTools::class),
            $settings,
            $container->get(SVGSanitizer::class),
            $container->get(UploadedDocumentStorage::class),
            $container->get(EntityConfigRegistry::class),
            $container->get(AttachmentReverseSearch::class),
            //The mock client does not resolve hosts, so the private network check must not wrap it
            true,
        );
    }

    private function createAttachment(): PartAttachment
    {
        $part = new Part();
        (new \ReflectionProperty($part, 'id'))->setValue($part, self::PART_ID);

        $attachment = new PartAttachment();
        $attachment->setName('datasheet');
        $attachment->setExternalPath('https://example.com/datasheet.pdf');
        $part->addAttachment($attachment);

        return $attachment;
    }

    public function testUnwritableFolderThrowsDownloadException(): void
    {
        //A file in place of the attachment folder makes creating the folder fail
        (new Filesystem())->dumpFile($this->folder, 'not a folder');

        $handler = $this->createHandler(new MockHttpClient(new MockResponse('%PDF-1.4 content')));
        $attachment = $this->createAttachment();

        try {
            $handler->handleUpload($attachment, new AttachmentUpload(file: null, downloadUrl: true));
            $this->fail('Expected an AttachmentDownloadException');
        } catch (AttachmentDownloadException $exception) {
            $this->assertStringStartsWith('Storage error:', $exception->getMessage());
        }

        $this->assertFalse($attachment->hasInternal());
    }

    public function testAbortedTransferRemovesTemporaryFile(): void
    {
        $body = static function (): \Generator {
            yield 'first part of the file';
            throw new \RuntimeException('Connection reset');
        };
        $handler = $this->createHandler(new MockHttpClient(new MockResponse($body())));
        $attachment = $this->createAttachment();

        try {
            $handler->handleUpload($attachment, new AttachmentUpload(file: null, downloadUrl: true));
            $this->fail('Expected an AttachmentDownloadException');
        } catch (AttachmentDownloadException $exception) {
            $this->assertStringStartsWith('Transport error:', $exception->getMessage());
        }

        $this->assertFalse($attachment->hasInternal());
        //The folder was created for the download, but the partial file must be gone
        $this->assertSame([], array_values(array_diff(scandir($this->folder) ?: [], ['.', '..'])));
    }

    public function testSuccessfulDownloadIsStored(): void
    {
        $handler = $this->createHandler(new MockHttpClient(new MockResponse('%PDF-1.4 content')));
        $attachment = $this->createAttachment();

        $handler->handleUpload($attachment, new AttachmentUpload(file: null, downloadUrl: true));

        $this->assertTrue($attachment->hasInternal());
        $this->assertSame('https://example.com/datasheet.pdf', $attachment->getExternalPath());
        $files = array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.pdf', $files[0]);
        $this->assertSame('%PDF-1.4 content', file_get_contents($this->folder.DIRECTORY_SEPARATOR.$files[0]));
    }

    public static function contentDispositionProvider(): \Generator
    {
        yield 'quoted' => ['attachment; filename="report.pdf"', 'report.pdf'];
        yield 'unquoted with further parameters' => ['attachment; filename=report.pdf; size=3', 'report.pdf'];
        yield 'unquoted with spaces' => ['attachment; filename=my report.pdf', 'my report.pdf'];
        yield 'semicolon inside quotes' => ['inline; filename="a;b.pdf"', 'a;b.pdf'];
        yield 'extended parameter' => ["attachment; filename*=UTF-8''%C3%9Cbersicht.pdf", 'Übersicht.pdf'];
        yield 'extended parameter wins' => ["attachment; filename=\"fallback.pdf\"; filename*=UTF-8''%C3%9C.pdf", 'Ü.pdf'];
        yield 'latin1 extended parameter' => ["attachment; filename*=ISO-8859-1''%DC.pdf", 'Ü.pdf'];
        yield 'path' => ['attachment; filename="../x/report.pdf"', 'report.pdf'];
        yield 'windows path' => ['attachment; filename="C:\\\\temp\\\\report.pdf"', 'report.pdf'];
        yield 'encoded path' => ["attachment; filename*=UTF-8''..%2Fx%2Freport.pdf", 'report.pdf'];
        //Without a usable name, the one from the URL is used
        yield 'no filename' => ['attachment', 'datasheet.pdf'];
        yield 'only a path' => ['attachment; filename="../"', 'datasheet.pdf'];
    }

    #[DataProvider('contentDispositionProvider')]
    public function testFilenameFromContentDisposition(string $header, string $expected): void
    {
        $response = new MockResponse('%PDF-1.4 content', ['response_headers' => ['Content-Disposition' => $header]]);
        $attachment = $this->createAttachment();

        $this->createHandler(new MockHttpClient($response))
            ->handleUpload($attachment, new AttachmentUpload(file: null, downloadUrl: true));

        $this->assertSame($expected, $attachment->getFilename());
        $this->assertStringEndsWith('.pdf', (string) $attachment->getInternalPath());
    }

    public static function urlFilenameProvider(): \Iterator
    {
        yield 'encoded' => ['https://example.com/My%20Data%C3%A4.pdf?a=b', 'My Dataä.pdf'];
        yield 'encoded directory' => ['https://example.com/a%2F..%2Fb.pdf', 'b.pdf'];
        yield 'too long for the database' => ['https://example.com/'.str_repeat('l', 400).'.pdf', str_repeat('l', 251).'.pdf'];
        yield 'too long without extension' => ['https://example.com/'.str_repeat('l', 400), str_repeat('l', 255)];
    }

    #[DataProvider('urlFilenameProvider')]
    public function testFilenameFromURL(string $url, string $expected): void
    {
        $attachment = $this->createAttachment();
        $attachment->setExternalPath($url);
        $this->createHandler(new MockHttpClient(new MockResponse('%PDF-1.4 content')))
            ->handleUpload($attachment, new AttachmentUpload(file: null, downloadUrl: true));

        self::assertSame($expected, $attachment->getFilename());
    }

    public function testDisabledDownloadsThrowDownloadException(): void
    {
        $handler = $this->createHandler(new MockHttpClient());
        static::getContainer()->get(AttachmentsSettings::class)->allowDownloads = false;

        $this->expectException(AttachmentDownloadException::class);
        $handler->handleUpload($this->createAttachment(), new AttachmentUpload(file: null, downloadUrl: true));
    }
}
