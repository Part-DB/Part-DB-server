<?php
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

declare(strict_types=1);


namespace App\Tests\API\Endpoints;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Tests\API\AuthenticatedApiTestCase;

final class AttachmentsEndpointTest extends AuthenticatedApiTestCase
{
    public function testGetCollection(): void
    {
        $response = static::createAuthenticatedClient()->request('GET', '/api/attachments');
        self::assertResponseIsSuccessful();
        //There should be 2 attachments in the database yet
        self::assertJsonContains([
            '@context' => '/api/contexts/Attachment',
            '@id' => '/api/attachments',
            '@type' => 'hydra:Collection',
            'hydra:totalItems' => 2,
        ]);
    }

    public function testCreateAttachmentGuessTypeFromElement(): void
    {
        $response = static::createAuthenticatedClient()->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1'
        ]]);

        //The attachment should be created successfully
        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'name' => 'test',
        ]);
    }

    public function testCreateAttachmentDiscriminatorColumn(): void
    {
        $response = static::createAuthenticatedClient()->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
            '_type' => "Part",
        ]]);

        //The attachment should be created successfully
        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'name' => 'test',
        ]);
    }

    public function testUploadFile(): void
    {
        $response = static::createAuthenticatedClient()->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
            '_type' => "Part",
            "upload" => [
                "data" => "data:@file/octet-stream;base64,LS0gcGhwTXlB",
                "filename" => "test.csv",
                "private" => true
            ],
        ]]);

        //The attachment should be created successfully
        self::assertResponseIsSuccessful();

        //Attachment must be set (not null)
        $array = json_decode($response->getContent(), true);

        self::assertNotNull($array['internal_path']);

        //Attachment must be private
        self::assertJsonContains([
            'private' => true,
        ]);
    }

    public function testEmptyUploadKeepsAttachmentPrivate(): void
    {
        $client = static::createAuthenticatedClient();
        $response = $client->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
            'upload' => [
                'data' => 'data:@file/octet-stream;base64,LS0gcGhwTXlB',
                'filename' => 'test.csv',
                'private' => true
            ],
        ]]);
        self::assertResponseIsSuccessful();
        $iri = $response->toArray()['@id'];

        //An upload object without an explicit privacy must not move the file to the public storage
        $client->request('PATCH', $iri, [
            'json' => ['upload' => new \stdClass()],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'private' => true,
        ]);
    }

    public function testCreateAttachmentWithExternalURL(): void
    {
        static::createAuthenticatedClient()->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
            'url' => 'https://example.com/test.pdf',
        ]]);

        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'external_path' => 'https://example.com/test.pdf',
        ]);
    }

    public function testShowInTableIsWritable(): void
    {
        foreach ([true, false] as $value) {
            self::createAuthenticatedClient()->request('PATCH', '/api/attachments/1', [
                'json' => ['show_in_table' => $value],
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
            ]);
            self::assertResponseIsSuccessful();
            self::assertJsonContains(['show_in_table' => $value]);
        }
    }

    public function testElementsAreNotLoadedOneByOne(): void
    {
        foreach (['/api/parts/1' => 'Part', '/api/parts/2' => 'Part', '/api/parts/3' => 'Part', '/api/categories/1' => 'Category', '/api/categories/2' => 'Category'] as $element => $type) {
            self::createAuthenticatedClient()->request('POST', '/api/attachments', ['json' => [
                'name' => 'Preload', 'url' => 'https://example.com/a.pdf', 'element' => $element, '_type' => $type, 'attachment_type' => '/api/attachment_types/1',
            ]]);
            self::assertResponseIsSuccessful();
        }

        $response = self::createAuthenticatedClient()->request('GET', '/api/attachments?name=Preload');
        self::assertResponseIsSuccessful();
        $names = array_column(array_column($response->toArray()['hydra:member'], 'element'), 'name');
        self::assertCount(5, $names);

        foreach (['parts', 'categories'] as $table) {
            $queries = array_filter(
                array_column(self::getContainer()->get('doctrine.debug_data_holder')->getData()['default'] ?? [], 'sql'),
                static fn(string $sql): bool => preg_match('/ FROM ["`]?'.$table.'\b/', $sql) === 1
            );
            self::assertCount(1, $queries, $table);
        }
    }

    public function testCreateAttachmentRejectsJavascriptURL(): void
    {
        static::createAuthenticatedClient()->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
            'url' => 'javascript:alert(document.cookie)//https://example.com/x.pdf',
        ]]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testUpdateAttachmentRejectsJavascriptURL(): void
    {
        static::createAuthenticatedClient()->request('PATCH', '/api/attachments/1', [
            'json' => ['url' => 'javascript:alert(1)'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testRemoveAttachment(): void
    {
        $response = static::createAuthenticatedClient()->request('DELETE', '/api/attachments/1');
        self::assertResponseIsSuccessful();
    }

    public static function fileTypeFilterProvider(): \Generator
    {
        yield 'allowed extension' => ['report.PDF', 201];
        yield 'other extension' => ['report.csv', 422];
        yield 'without extension' => ['report', 422];
        yield 'without filename' => [null, 422];
    }

    #[DataProvider('fileTypeFilterProvider')]
    public function testUploadMustMatchFileTypeFilter(?string $filename, int $status): void
    {
        $client = static::createAuthenticatedClient();
        $client->disableReboot();
        $client->request('PATCH', '/api/attachment_types/1', [
            'json' => ['filetype_filter' => '.pdf'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseIsSuccessful();

        $client->request('POST', '/api/attachments', ['json' => [
            'name' => 'test',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
            'upload' => array_filter(['data' => 'data:@file/octet-stream;base64,LS0gcGhwTXlB', 'filename' => $filename]),
        ]]);

        self::assertResponseStatusCodeSame($status);
    }
}
