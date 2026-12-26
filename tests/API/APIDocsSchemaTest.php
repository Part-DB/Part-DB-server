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

    #[DataProvider('returnedPropertiesProvider')]
    public function testSchemasOnlyContainReturnedProperties(string $path, array $internalProperties): void
    {
        $response = self::createAuthenticatedClient()->request('GET', str_replace('{id}', '1', $path), ['headers' => ['Accept' => 'application/json']]);
        self::assertResponseIsSuccessful();

        $docs = $this->getDocs();
        $schema = $this->resolve($docs, $docs['paths'][$path]['get']['responses']['200']['content']['application/json']['schema']);
        $documented = array_keys($schema['properties']);

        self::assertSame([], array_diff(array_keys($response->toArray()), $documented));
        self::assertSame([], array_intersect($internalProperties, $documented));
    }

    public static function returnedPropertiesProvider(): \Iterator
    {
        yield 'user' => ['/api/users/{id}', ['password', 'salt', 'pw_reset_token', 'googleAuthenticatorSecret', 'backupCodes', 'permissions', 'api_tokens']];
        yield 'footprint' => ['/api/footprints/{id}', ['children', 'level', 'pathArray', 'not_selectable']];
        yield 'part' => ['/api/parts/{id}', ['bulkImportJobParts', 'visible', 'tagEntities']];
    }

    /**
     * Regression guard for https://github.com/Part-DB/Part-DB-server/issues/862 and
     * https://github.com/Part-DB/Part-DB-server/issues/1414: properties must not be documented in snake_case and camelCase.
     */
    public function testPropertiesAreNotDuplicated(): void
    {
        foreach ($this->getDocs()['components']['schemas'] as $name => $schema) {
            $properties = array_map(static fn(string $property): string => strtolower(str_replace('_', '', $property)), array_keys($schema['properties'] ?? []));
            self::assertSame(array_unique($properties), $properties, $name);
        }
    }

    public function testJsonApiFormatIsNotSupported(): void
    {
        self::createAuthenticatedClient()->request('GET', '/api/parts/1', ['headers' => ['Accept' => 'application/vnd.api+json']]);
        self::assertResponseStatusCodeSame(406);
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
