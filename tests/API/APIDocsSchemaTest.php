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

namespace App\Tests\API;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Ensures that the schemas in the OpenAPI documentation match the behavior of the API.
 */
final class APIDocsSchemaTest extends AuthenticatedApiTestCase
{
    private const JSON_API = 'application/vnd.api+json';

    private function getDocs(): array
    {
        $normalizer = self::getContainer()->get('api_platform.openapi.normalizer');
        self::assertInstanceOf(NormalizerInterface::class, $normalizer);

        return $normalizer->normalize(self::getContainer()->get(OpenApiFactoryInterface::class)(), 'json');
    }

    private function resolve(array $docs, array $schema): array
    {
        return isset($schema['$ref']) ? $docs['components']['schemas'][basename((string) $schema['$ref'])] : $schema;
    }

    #[DataProvider('jsonApiProvider')]
    public function testJsonApiSchemasOnlyContainReturnedProperties(string $path, array $internalProperties): void
    {
        $response = self::createAuthenticatedClient()->request('GET', str_replace('{id}', '1', $path), ['headers' => ['Accept' => self::JSON_API]]);
        self::assertResponseIsSuccessful();
        $returned = $response->toArray()['data'];

        $docs = $this->getDocs();
        $schema = $this->resolve($docs, $docs['paths'][$path]['get']['responses']['200']['content'][self::JSON_API]['schema']);
        $documented = $this->resolve($docs, $schema['properties']['data'])['properties'];

        foreach (['attributes', 'relationships'] as $type) {
            $properties = array_keys($documented[$type]['properties']);
            self::assertSame([], array_diff(array_keys($returned[$type] ?? []), $properties));
            self::assertSame([], array_intersect($internalProperties, $properties));
        }
    }

    public static function jsonApiProvider(): \Iterator
    {
        yield 'user' => ['/api/users/{id}', ['password', 'salt', 'pw_reset_token', 'googleAuthenticatorSecret', 'backupCodes', 'permissions', 'api_tokens']];
        yield 'footprint' => ['/api/footprints/{id}', ['children', 'level', 'pathArray', 'not_selectable']];
        yield 'part' => ['/api/parts/{id}', ['bulkImportJobParts', 'visible', 'tagEntities']];
    }

    #[DataProvider('linkedElementProvider')]
    public function testLinkedElementsAreWrittenAsIri(string $path, string $method, string $contentType, string $property): void
    {
        $docs = $this->getDocs();
        $schema = $this->resolve($docs, $docs['paths'][$path][$method]['requestBody']['content'][$contentType]['schema']);

        self::assertStringContainsString('iri-reference', json_encode($schema['properties'][$property], JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('$ref', json_encode($schema['properties'][$property], JSON_THROW_ON_ERROR));
    }

    public static function linkedElementProvider(): \Iterator
    {
        yield 'footprint' => ['/api/parts', 'post', 'application/json', 'footprint'];
        yield 'footprint in PATCH' => ['/api/parts/{id}', 'patch', 'application/merge-patch+json', 'footprint'];
        yield 'category' => ['/api/parts', 'post', 'application/ld+json', 'category'];
        yield 'supplier' => ['/api/orderdetails', 'post', 'application/json', 'supplier'];
        yield 'owner of an attachment' => ['/api/attachments', 'post', 'application/json', 'element'];
        yield 'owner of a parameter' => ['/api/parameters', 'post', 'application/json', 'element'];
    }

    /**
     * Elements owned by the written element can be created together with it.
     */
    public function testOwnedElementsAreWrittenAsObjects(): void
    {
        $docs = $this->getDocs();
        $schema = $this->resolve($docs, $docs['paths']['/api/parts']['post']['requestBody']['content']['application/json']['schema']);

        foreach (['partLots', 'attachments', 'parameters'] as $property) {
            $element = $this->resolve($docs, $schema['properties'][$property]['items']);
            self::assertArrayHasKey('properties', $element, $property);
        }

        //The elements linked by these are also passed as IRI
        $lot = $this->resolve($docs, $schema['properties']['partLots']['items']);
        self::assertStringNotContainsString('$ref', json_encode($lot['properties']['storage_location'], JSON_THROW_ON_ERROR));
    }
}
