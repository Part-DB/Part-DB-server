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

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\State\Pagination\Pagination;
use App\Entity\Parts\Part;
use PHPUnit\Framework\Attributes\DataProvider;

final class PartEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/parts';
    }

    public function testGetCollection(): void
    {
        $this->_testGetCollection();
        self::assertJsonContains([
            'hydra:totalItems' => 3,
        ]);
    }

    public function testGetItem(): void
    {
        $this->_testGetItem(1);
        $this->_testGetItem(2);
        $this->_testGetItem(3);
    }

    public function testCreateItem(): void
    {
        $this->_testPostItem([
            'name' => 'Test Part',
            'description' => 'This is a test part',
            'category' => '/api/categories/1',
            'manufacturer' => '/api/manufacturers/1',
        ]);
    }

    public function testUpdateItem(): void
    {
        $this->_testPatchItem(1, [
            'name' => 'Test Part Updated',
            'category' => '/api/categories/2',
            'manufacturer' => '/api/manufacturers/2',
        ]);
    }

    public function testDeleteItem(): void
    {
        $this->_testDeleteItem(1);
    }

    public function testTagsAreReadAndWrittenAsListOfNames(): void
    {
        //Tags are transferred as list of their names, duplicates are merged
        $this->_testPatchItem(1, [
            'tags' => ['SMD', 'smd', ' Resistor ', ''],
        ]);
        self::assertJsonContains(['tags' => ['Resistor', 'SMD']]);

        //A tag which already exists (here from the fixtures) is reused, regardless of its case
        $this->_testPatchItem(1, [
            'tags' => ['TEST', 'SMD'],
        ]);
        self::assertJsonContains(['tags' => ['SMD', 'test']]);

        //Other changes keep the tags, and an empty list removes them
        $response = $this->_testPatchItem(1, ['comment' => 'Changed']);
        self::assertSame(['SMD', 'test'], $response->toArray()['tags']);
        $response = $this->_testPatchItem(1, ['tags' => []]);
        self::assertSame([], $response->toArray()['tags']);
    }

    public function testTagsCanBeSetOnCreation(): void
    {
        $response = $this->_testPostItem(['name' => 'Tagged', 'category' => '/api/categories/1', 'tags' => ['SMD', 'test']]);
        self::assertSame(['SMD', 'test'], $response->toArray()['tags']);
    }

    #[DataProvider('invalidTagsProvider')]
    public function testInvalidTagsAreRejected(mixed $tags): void
    {
        $client = self::createAuthenticatedClient();
        $client->request('PATCH', $this->getItemPath(2), [
            'json' => ['tags' => $tags],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        $status = $client->getResponse()?->getStatusCode();
        self::assertContains($status, [400, 422]);

        $client->request('GET', $this->getItemPath(2));
        self::assertJsonContains(['tags' => ['Part2', 'test']]);
    }

    public static function invalidTagsProvider(): \Iterator
    {
        yield 'format of Part-DB 2.x' => ['SMD,Resistor'];
        yield 'name with comma' => [['SMD,Resistor']];
        yield 'no text' => [[1]];
    }

    public function testTagsCanBeSelectedAsProperty(): void
    {
        $response = self::createAuthenticatedClient()->request('GET', $this->getItemPath(2).'?properties[]=tags');
        self::assertResponseIsSuccessful();
        self::assertSame(['Part2', 'test'], $response->toArray()['tags']);
        self::assertArrayNotHasKey('name', $response->toArray());
    }

    public function testFilterByTag(): void
    {
        $client = self::createAuthenticatedClient();
        $client->request('GET', $this->getBasePath().'?tags=PART2');
        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'hydra:totalItems' => 1,
            'hydra:member' => [['name' => 'Part 2']],
        ]);
    }

    public function testTagsOfACollectionAreLoadedWithOneQuery(): void
    {
        $this->_testPatchItem(1, ['tags' => ['common', 'tag1']]);
        $this->_testPatchItem(2, ['tags' => ['common', 'tag2']]);

        $response = self::createAuthenticatedClient()->request('GET', $this->getBasePath());
        self::assertResponseIsSuccessful();

        $tags = array_column($response->toArray()['hydra:member'], 'tags', 'id');
        self::assertCount(3, $tags);
        self::assertSame(['common', 'tag1'], $tags[1]);
        self::assertSame(['common', 'tag2'], $tags[2]);

        $queries = array_column(self::getContainer()->get('doctrine.debug_data_holder')->getData()['default'], 'sql');
        self::assertCount(1, array_filter($queries, static fn(string $sql): bool => str_contains($sql, 'parts_tags')));
    }

    public function testItemsPerPageIsLimited(): void
    {
        $response = self::createAuthenticatedClient()->request('GET', $this->getBasePath().'?itemsPerPage=2');
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['hydra:totalItems' => 3]);
        self::assertCount(2, $response->toArray()['hydra:member']);

        //The responses do not contain the used page size, so check the limit for the operation directly
        $operation = self::getContainer()->get(ResourceMetadataCollectionFactoryInterface::class)->create(Part::class)
            ->getOperation(forceCollection: true);
        $pagination = self::getContainer()->get('api_platform.pagination');
        self::assertInstanceOf(Pagination::class, $pagination);
        self::assertSame(500, $pagination->getLimit($operation, ['filters' => ['itemsPerPage' => 500]]));
        self::assertSame(500, $pagination->getLimit($operation, ['filters' => ['itemsPerPage' => 1000000]]));
    }

    #[DataProvider('arrayFilterProvider')]
    public function testEntityFiltersRejectArrays(string $query): void
    {
        self::createAuthenticatedClient()->request('GET', $this->getBasePath().'?'.$query);
        self::assertResponseStatusCodeSame(400);
    }

    public static function arrayFilterProvider(): \Iterator
    {
        yield 'category' => ['category[]=1'];
        yield 'storage location' => ['storage_location[]=1'];
    }

    #[DataProvider('unknownElementFilterProvider')]
    public function testEntityFiltersIgnoreUnknownElements(string $query, int $expected): void
    {
        self::createAuthenticatedClient()->request('GET', $this->getBasePath().'?'.$query);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['hydra:totalItems' => $expected]);
    }

    public static function unknownElementFilterProvider(): \Iterator
    {
        yield 'only the element' => ['category=99999', 0];
        yield 'with direct children' => ['category=99999%2B', 0];
        yield 'with all children' => ['category=99999%2B%2B', 0];
        yield 'storage location with direct children' => ['storage_location=99999%2B', 0];
        yield 'together with an existing element' => ['category=99999%2B,1%2B%2B', 3];
    }

    public function testMasterPictureAttachmentPatchWithIRI(): void
    {
        $client = static::createAuthenticatedClient();

        // Create a new attachment with a picture URL for Part 1
        $response = $client->request('POST', '/api/attachments', ['json' => [
            'name' => 'Test Picture',
            'url' => 'http://example.com/test.jpg',
            '_type' => 'Part',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
        ]]);
        self::assertResponseIsSuccessful();
        $attachmentIri = $response->toArray()['@id'];

        // Now PATCH Part 1 to set master_picture_attachment
        $client->request('PATCH', '/api/parts/1', [
            'json' => ['master_picture_attachment' => $attachmentIri],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['master_picture_attachment' => ['@id' => $attachmentIri]]);
    }

    public function testMasterPictureAttachmentPatchWithArray(): void
    {
        $client = static::createAuthenticatedClient();

        // Create a new attachment with a picture URL for Part 1
        $response = $client->request('POST', '/api/attachments', ['json' => [
            'name' => 'Test Picture',
            'url' => 'http://example.com/test.jpg',
            '_type' => 'Part',
            'element' => '/api/parts/1',
            'attachment_type' => '/api/attachment_types/1',
        ]]);
        self::assertResponseIsSuccessful();
        $attachmentIri = $response->toArray()['@id'];

        // Now PATCH Part 1 to set master_picture_attachment
        $client->request('PATCH', '/api/parts/1', [
            'json' => ['master_picture_attachment' => ['@id' => $attachmentIri, '_type' => 'Part']],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['master_picture_attachment' => ['@id' => $attachmentIri]]);
    }

    public function testCreateItemWithNestedPartLots(): void
    {
        $client = static::createAuthenticatedClient();

        $response = $client->request('POST', '/api/parts', ['json' => [
            'name' => 'Part with nested lots',
            'category' => '/api/categories/1',
            'partLots' => [
                [
                    'description' => 'Nested lot',
                    'comment' => 'Created together with the part',
                    'amount' => 42,
                    'storage_location' => '/api/storage_locations/1',
                ],
            ],
        ]]);
        self::assertResponseIsSuccessful();

        $lots = $response->toArray()['partLots'];
        self::assertCount(1, $lots);
        self::assertSame('Nested lot', $lots[0]['description']);
        self::assertSame('Created together with the part', $lots[0]['comment']);
        self::assertEqualsWithDelta(42.0, $lots[0]['amount'], 0.0001);
        self::assertSame('/api/storage_locations/1', $lots[0]['storage_location']['@id']);
    }

    public function testUpdateItemWithNestedPartLots(): void
    {
        $client = static::createAuthenticatedClient();

        $response = $client->request('POST', '/api/parts', ['json' => [
            'name' => 'Part with lots to update',
            'category' => '/api/categories/1',
            'partLots' => [
                ['description' => 'Existing lot', 'amount' => 5, 'storage_location' => '/api/storage_locations/1'],
            ],
        ]]);
        self::assertResponseIsSuccessful();
        $created = $response->toArray();
        $partIri = $created['@id'];
        $existingLotIri = $created['partLots'][0]['@id'];

        //Keep the existing lot (referenced by its IRI) and add a new one in the same request
        $client->request('PATCH', $partIri, [
            'json' => ['partLots' => [
                $existingLotIri,
                ['description' => 'New lot', 'amount' => 7, 'storage_location' => '/api/storage_locations/2'],
            ]],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseIsSuccessful();

        //Fetch the part again to check what was actually persisted
        $lots = $client->request('GET', $partIri)->toArray()['partLots'];
        self::assertCount(2, $lots);
        $byIri = array_column($lots, null, '@id');

        self::assertArrayHasKey($existingLotIri, $byIri);
        self::assertSame('Existing lot', $byIri[$existingLotIri]['description']);
        self::assertEqualsWithDelta(5.0, $byIri[$existingLotIri]['amount'], 0.0001);
        self::assertSame('/api/storage_locations/1', $byIri[$existingLotIri]['storage_location']['@id']);

        unset($byIri[$existingLotIri]);
        $newLot = array_values($byIri)[0];
        self::assertSame('New lot', $newLot['description']);
        self::assertEqualsWithDelta(7.0, $newLot['amount'], 0.0001);
        self::assertSame('/api/storage_locations/2', $newLot['storage_location']['@id']);
    }
}
