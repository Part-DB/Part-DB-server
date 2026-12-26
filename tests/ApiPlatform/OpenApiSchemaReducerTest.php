<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\ApiPlatform;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use App\ApiPlatform\OpenApiSchemaReducer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class OpenApiSchemaReducerTest extends KernelTestCase
{
    private const PREFIX = '#/components/schemas/';

    public function testReduce(): void
    {
        $name = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $category = static fn(string $attachment): array => ['properties' => ['attachment' => ['$ref' => self::PREFIX.$attachment]]];

        $result = OpenApiSchemaReducer::reduce([
            'paths' => [
                '/a' => ['$ref' => self::PREFIX.'Category-Read'],
                '/b' => ['$ref' => self::PREFIX.'Category-Read.in-Part'],
                '/c' => ['discriminator' => ['mapping' => ['part' => self::PREFIX.'Attachment-Read.in-Part']]],
                '/d' => ['$ref' => self::PREFIX.'Attachment.jsonld-Read'],
                '/e' => ['$ref' => self::PREFIX.'Footprint-Read'],
                '/f' => ['$ref' => self::PREFIX.'Category-Write'],
            ],
            'components' => ['schemas' => [
                'Attachment-Read.in-Category' => $name,
                'Attachment-Read.in-Part' => $name,
                //Other formats and entities are kept separate, even if they are identical
                'Attachment.jsonld-Read' => $name,
                'Footprint-Read' => $name,
                //These are only identical after the attachments were merged
                'Category-Read.in-Part' => $category('Attachment-Read.in-Part'),
                'Category-Read' => $category('Attachment-Read.in-Category'),
                'Category-Write' => ['type' => 'object'],
                'Unused' => $category('OnlyUsedByUnused'),
                'OnlyUsedByUnused' => $name,
            ], 'securitySchemes' => ['token' => ['type' => 'http']]],
        ]);

        self::assertSame([
            'Attachment-Read', 'Attachment.jsonld-Read', 'Footprint-Read', 'Category-Read', 'Category-Write',
        ], array_keys($result['components']['schemas']));
        self::assertSame($category('Attachment-Read'), $result['components']['schemas']['Category-Read']);
        self::assertSame(self::PREFIX.'Category-Read', $result['paths']['/a']['$ref']);
        self::assertSame(self::PREFIX.'Category-Read', $result['paths']['/b']['$ref']);
        self::assertSame(self::PREFIX.'Attachment-Read', $result['paths']['/c']['discriminator']['mapping']['part']);
        self::assertSame(['token' => ['type' => 'http']], $result['components']['securitySchemes']);
    }

    public function testNamesOnlyContainTheOuterEntityIfNeeded(): void
    {
        $schemas = [
            'EDACategoryInfo-Read.in-Category' => ['type' => 'object'],
            'EDACategoryInfo.jsonld-Read.in-Category' => ['type' => 'object'],
            //The entity's own endpoints use a different schema
            'Category-Read' => ['type' => 'object'],
            'Category-Read.in-Part' => ['type' => 'string'],
            //Nested with different content, so the names are needed to distinguish them
            'Attachment-Read.in-Part' => ['type' => 'object'],
            'Attachment-Read.in-Tag' => ['type' => 'string'],
        ];
        $result = OpenApiSchemaReducer::reduce([
            'paths' => array_map(static fn(string $name): array => ['$ref' => self::PREFIX.$name], array_keys($schemas)),
            'components' => ['schemas' => $schemas],
        ]);

        $expected = [
            'EDACategoryInfo-Read', 'EDACategoryInfo.jsonld-Read', 'Category-Read', 'Category-Read.nested',
            'Attachment-Read.in-Part', 'Attachment-Read.in-Tag',
        ];
        self::assertSame($expected, array_keys($result['components']['schemas']));
        self::assertSame(array_map(static fn(string $name): string => self::PREFIX.$name, $expected), array_column($result['paths'], '$ref'));
    }

    public function testDocumentationWithoutSchemasIsNotChanged(): void
    {
        self::assertSame(['paths' => []], OpenApiSchemaReducer::reduce(['paths' => []]));
    }

    public function testAllReferencesOfTheApiDocumentationExist(): void
    {
        self::bootKernel();
        $normalizer = self::getContainer()->get('api_platform.openapi.normalizer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);
        $docs = $normalizer->normalize(self::getContainer()->get(OpenApiFactoryInterface::class)(), 'json');

        $references = [];
        array_walk_recursive($docs, static function (mixed $value) use (&$references): void {
            if (is_string($value) && str_starts_with($value, self::PREFIX)) {
                $references[substr($value, strlen(self::PREFIX))] = true;
            }
        });

        //Every referenced schema exists, and there are no schemas which are not used
        self::assertEqualsCanonicalizing(array_keys($references), array_keys($docs['components']['schemas']));
        //The same attachments are used everywhere, so there must not be a separate schema for each entity
        self::assertArrayHasKey('Attachment-Read.nested', $docs['components']['schemas']);
        self::assertArrayHasKey('EDACategoryInfo.jsonld-Read', $docs['components']['schemas']);
        self::assertSame([], preg_grep('/\.in-/', array_keys($docs['components']['schemas'])));
    }
}
