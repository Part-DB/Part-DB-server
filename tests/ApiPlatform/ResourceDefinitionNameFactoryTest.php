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

namespace App\Tests\ApiPlatform;

use ApiPlatform\JsonSchema\DefinitionNameFactory;
use ApiPlatform\JsonSchema\Schema;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use App\ApiPlatform\ResourceDefinitionNameFactory;
use App\Entity\Parts\Category;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ResourceDefinitionNameFactoryTest extends KernelTestCase
{
    public static function nameProvider(): \Generator
    {
        yield 'own read groups' => ['Category-Read', ['groups' => ['category:read'], 'openapi_definition_name' => 'Read']];
        yield 'own write groups' => ['Category-Write', ['groups' => ['category:write'], 'openapi_definition_name' => 'Write', 'schema_type' => Schema::TYPE_INPUT]];
        yield 'groups of an outer resource' => ['Category-Read.in-PartLot', ['groups' => ['part_lot:read', 'api:basic:read'], 'openapi_definition_name' => 'Read']];
        yield 'intermediate schema of JSON:API' => ['Category', ['groups' => null, 'openapi_definition_name' => 'Read']];
        yield 'JSON:API' => ['Category.jsonapi-Read', ['groups' => null, 'openapi_definition_name' => 'Read'], 'jsonapi'];
    }

    #[DataProvider('nameProvider')]
    public function testCreate(string $expected, array $context, string $format = 'json'): void
    {
        $operation = new Get(
            shortName: 'Category',
            class: Category::class,
            normalizationContext: ['groups' => ['category:read'], 'openapi_definition_name' => 'Read'],
            denormalizationContext: ['groups' => ['category:write'], 'openapi_definition_name' => 'Write'],
        );

        $factory = new ResourceDefinitionNameFactory(new DefinitionNameFactory());
        self::assertSame($expected, $factory->create(Category::class, $format, Category::class, $operation, $context));
    }

    public function testDocumentedPropertiesMatchTheSerializerGroupsOfTheResource(): void
    {
        self::bootKernel();
        $schemas = self::getContainer()->get(OpenApiFactoryInterface::class)()->getComponents()->getSchemas();
        self::assertNotNull($schemas);

        $category = $schemas['Category-Read']['properties'];
        self::assertArrayHasKey('full_path', $category);
        //These have no serializer group, and are therefore never returned
        self::assertArrayNotHasKey('level', $category);
        self::assertArrayNotHasKey('pathArray', $category);

        //Must not be replaced by the reduced schema of a currency nested in another resource
        self::assertArrayHasKey('iso_code', $schemas['Currency-Read']['properties']);
    }

    /**
     * If two resources would share the name of their nested schemas, one would overwrite the schemas of the other.
     */
    public function testNestedDefinitionNamesAreUnique(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $metadataFactory = $container->get(ResourceMetadataCollectionFactoryInterface::class);

        $groupsByName = [];
        foreach ($container->get(ResourceNameCollectionFactoryInterface::class)->create() as $class) {
            foreach ($metadataFactory->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    foreach ([$operation->getNormalizationContext(), $operation->getDenormalizationContext()] as $context) {
                        if (!isset($context['openapi_definition_name'], $context['groups'])) {
                            continue;
                        }

                        $name = ResourceDefinitionNameFactory::nestedDefinitionName($context['openapi_definition_name'], $context['groups']);
                        $groupsByName[$name] ??= $context['groups'];
                        self::assertSame($groupsByName[$name], $context['groups'], sprintf('"%s" is used for different groups (%s)', $name, $class));
                    }
                }
            }
        }

        self::assertNotEmpty($groupsByName);
    }
}
