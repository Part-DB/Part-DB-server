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

namespace App\Tests\API;

use App\Entity\Attachments\Attachment;
use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\Supplier;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Linked entities have their own permissions, so they must not be modified through the object linking to them.
 */
final class NestedRelationWriteTest extends AuthenticatedApiTestCase
{
    public static function nestedWriteProvider(): \Generator
    {
        $parts = '/api/parts/1';
        yield 'category' => [$parts, ['category' => ['name' => 'HACKED']]];
        yield 'category selected by id' => [$parts, ['category' => ['id' => 2, 'name' => 'HACKED']]];
        yield 'footprint' => [$parts, ['footprint' => ['name' => 'HACKED']]];
        yield 'manufacturer' => [$parts, ['manufacturer' => ['name' => 'HACKED']]];
        yield 'measurement unit' => [$parts, ['partUnit' => ['name' => 'HACKED']], 400];
        yield 'storage location of a part lot' => ['/api/part_lots/1', ['storage_location' => ['name' => 'HACKED']]];
        yield 'storage location of a nested part lot' => [$parts, ['partLots' => [['storage_location' => ['name' => 'HACKED']]]], 400];
        yield 'supplier' => ['/api/orderdetails/1', ['supplier' => ['name' => 'HACKED']]];
        yield 'part of an orderdetail' => ['/api/orderdetails/1', ['part' => ['name' => 'HACKED']]];
    }

    /**
     * API Platform returns a 422 with a constraint violation, if the property has a validator constraint, and a 400 otherwise.
     */
    #[DataProvider('nestedWriteProvider')]
    public function testLinkedEntityCanNotBeWritten(string $url, array $body, int $expectedStatus = 422): void
    {
        $client = self::createAuthenticatedClient();

        $client->request('PATCH', $url, ['json' => $body, 'headers' => ['Content-Type' => 'application/merge-patch+json']]);

        self::assertResponseStatusCodeSame($expectedStatus);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        foreach ([Category::class, Supplier::class, Part::class] as $class) {
            self::assertNull($em->getRepository($class)->findOneBy(['name' => 'HACKED']), $class);
        }
        foreach ($em->getConnection()->createSchemaManager()->listTableNames() as $table) {
            if (in_array($table, ['footprints', 'manufacturers', 'measurement_units', 'storelocations'], true)) {
                self::assertSame(0, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM $table WHERE name = 'HACKED'"), $table);
            }
        }
    }

    public static function formatProvider(): \Generator
    {
        yield 'json' => ['application/json', ['category' => ['name' => 'HACKED']]];
        yield 'json with id' => ['application/json', ['category' => ['id' => 2, 'name' => 'HACKED']]];
    }

    #[DataProvider('formatProvider')]
    public function testLinkedEntityCanNotBeWrittenInOtherFormats(string $accept, array $body): void
    {
        $response = self::createAuthenticatedClient()->request('PATCH', '/api/parts/1', ['json' => $body, 'headers' => [
            'Content-Type' => 'application/merge-patch+json',
            'Accept' => $accept,
        ]]);

        self::assertLessThan(500, $response->getStatusCode());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->getRepository(Category::class)->findOneBy(['name' => 'HACKED']));
    }

    public static function ownAttachmentProvider(): \Generator
    {
        yield 'preview picture' => ['/api/parts/1', 'master_picture_attachment', 'Part', '/api/parts/1'];
        yield '3D model' => ['/api/footprints/1', 'footprint_3d', 'Footprint', '/api/footprints/1'];
    }

    #[DataProvider('ownAttachmentProvider')]
    public function testOwnAttachmentCanBeEditedAndIsValidated(string $url, string $property, string $type, string $element): void
    {
        $client = self::createAuthenticatedClient();
        $client->disableReboot();
        $patch = static fn (array $value) => $client->request('PATCH', $url, [
            'json' => [$property => $value],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        $iri = $client->request('POST', '/api/attachments', ['json' => ['name' => 'old', 'url' => 'https://example.com/a.jpg',
            '_type' => $type, 'element' => $element, 'attachment_type' => '/api/attachment_types/1']])->toArray()['@id'];
        $client->request('PATCH', $url, ['json' => [$property => $iri], 'headers' => ['Content-Type' => 'application/merge-patch+json']]);
        self::assertResponseIsSuccessful();

        $patch(['name' => 'new']);
        self::assertResponseIsSuccessful();

        $patch(['url' => 'javascript:alert(1)']);
        self::assertResponseStatusCodeSame(422);

        $client->request('GET', $iri);
        self::assertJsonContains(['name' => 'new', 'external_path' => 'https://example.com/a.jpg']);
    }

    public function testNewLinkedEntityCanNotBeCreated(): void
    {
        self::createAuthenticatedClient()->request('POST', '/api/parts', ['json' => ['name' => 'New', 'category' => ['name' => 'HACKED']]]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testLinkedEntityCanBeReferencedByObject(): void
    {
        self::createAuthenticatedClient()->request('PATCH', '/api/parts/1', [
            'json' => ['category' => ['@id' => '/api/categories/2', 'name' => 'HACKED']],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        self::assertResponseIsSuccessful();
        //The link is changed, but the other fields of the object are ignored
        self::assertJsonContains(['category' => ['@id' => '/api/categories/2']]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertNotSame('HACKED', $em->find(Category::class, 2)?->getName());
    }

    public static function attachmentAndParameterOwnerProvider(): \Iterator
    {
        yield 'attachment type' => ['/api/attachment_types', 'AttachmentType'];
        yield 'category' => ['/api/categories', 'Category'];
        yield 'currency' => ['/api/currencies', 'Currency', ['iso_code' => 'ISK']];
        yield 'custom state' => ['/api/part_custom_states', 'PartCustomState'];
        yield 'footprint' => ['/api/footprints', 'Footprint'];
        yield 'manufacturer' => ['/api/manufacturers', 'Manufacturer'];
        yield 'measurement unit' => ['/api/measurement_units', 'MeasurementUnit'];
        yield 'part' => ['/api/parts', 'Part', ['category' => '/api/categories/1']];
        yield 'project' => ['/api/projects', 'Project'];
        yield 'storage location' => ['/api/storage_locations', 'StorageLocation'];
        yield 'supplier' => ['/api/suppliers', 'Supplier'];
        yield 'tag' => ['/api/tags', 'Tag'];
    }

    /**
     * All fields of the attachments and parameters must be writable, when they are created together with their owner.
     */
    #[DataProvider('attachmentAndParameterOwnerProvider')]
    public function testAttachmentsAndParametersCanBeCreatedWithTheirOwner(string $url, string $type, array $data = []): void
    {
        $response = self::createAuthenticatedClient()->request('POST', $url, ['json' => $data + [
            'name' => 'Nested write',
            'attachments' => [[
                '_type' => $type, 'name' => 'Nested attachment', 'url' => 'https://example.com/a.pdf',
                'attachment_type' => '/api/attachment_types/1', 'show_in_table' => true,
            ]],
            'parameters' => [['_type' => $type, 'name' => 'Nested parameter', 'symbol' => 'U', 'value_typical' => 5.5, 'unit' => 'V']],
        ]]);
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $attachment = $em->getRepository(Attachment::class)->findOneBy(['name' => 'Nested attachment']);
        self::assertSame('https://example.com/a.pdf', $attachment?->getExternalPath());
        self::assertSame(1, $attachment->getAttachmentType()?->getID());
        self::assertTrue($attachment->getShowInTable());
        $parameter = $em->getRepository(AbstractParameter::class)->findOneBy(['name' => 'Nested parameter']);
        self::assertSame('U', $parameter?->getSymbol());
        self::assertSame(5.5, $parameter->getValueTypical());
        self::assertSame('V', $parameter->getUnit());
    }

    public static function newOwnAttachmentProvider(): \Generator
    {
        foreach (['application/ld+json', 'application/json'] as $format) {
            yield 'preview picture as '.$format => ['/api/categories/1', 'master_picture_attachment', 'Category', $format];
            yield '3D model as '.$format => ['/api/footprints/1', 'footprint_3d', 'Footprint', $format];
        }
    }

    /**
     * New attachments must be created by their own endpoint first. The HTTP status must match the one in the body.
     */
    #[DataProvider('newOwnAttachmentProvider')]
    public function testNewOwnAttachmentCanNotBeCreatedThroughRelation(string $url, string $property, string $type, string $format): void
    {
        $response = self::createAuthenticatedClient()->request('PATCH', $url, [
            'json' => [$property => ['_type' => $type, 'name' => 'New', 'url' => 'https://example.com/a.jpg', 'attachment_type' => '/api/attachment_types/1']],
            'headers' => ['Content-Type' => 'application/merge-patch+json', 'Accept' => $format],
        ]);

        self::assertResponseStatusCodeSame(400);
        $error = $response->toArray(false);
        self::assertSame(400, $error['status']);
        self::assertStringContainsString('You tried to create a new entity through the relation', $error['detail']);
    }
}
