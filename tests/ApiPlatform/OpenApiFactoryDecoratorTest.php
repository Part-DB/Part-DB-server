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
namespace App\Tests\ApiPlatform;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Schema;
use ApiPlatform\OpenApi\OpenApi;
use App\ApiPlatform\OpenApiFactoryDecorator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class OpenApiFactoryDecoratorTest extends TestCase
{
    public function testUnknownTypesAreRemovedFromComponentSchemas(): void
    {
        //Regression guard for https://github.com/Part-DB/Part-DB-server/issues/1414:
        //"unknown_type" is not a valid OpenAPI type and breaks generated clients
        $partSchema = new Schema();
        $partSchema['type'] = 'object';
        $partSchema['properties'] = new \ArrayObject([
            'name' => ['type' => 'string'],
            //A property named "type" is a schema like any other, not the
            //"type" keyword of the properties map holding it
            'type' => ['type' => 'integer', 'enum' => [0, 1, 2]],
            'kind' => ['type' => 'string', 'enum' => ['unknown_type', 'other']],
            'association' => [
                'type' => 'object',
                'properties' => ['type' => ['type' => 'unknown_type']],
                'default' => ['type' => 'unknown_type'],
            ],
            'groupedParameters' => ['type' => 'unknown_type'],
            'nested' => new \ArrayObject([
                'type' => ['unknown_type', 'null'],
                'items' => ['type' => 'unknown_type'],
            ]),
        ]);

        $openApi = new OpenApi(
            new Info('Part-DB', '1.0.0'),
            [],
            new Paths(),
            new Components(new \ArrayObject(['Part-Read' => $partSchema])),
        );

        $decorated = $this->createStub(OpenApiFactoryInterface::class);
        $decorated->method('__invoke')->willReturn($openApi);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://example.com/oauth');

        $result = (new OpenApiFactoryDecorator($decorated, $urlGenerator))();

        $properties = $result->getComponents()->getSchemas()['Part-Read']['properties'];
        $this->assertSame(['type' => 'string'], $properties['name']);
        $this->assertSame(['type' => 'integer', 'enum' => [0, 1, 2]], $properties['type']);
        $this->assertSame(['type' => 'string', 'enum' => ['unknown_type', 'other']], $properties['kind']);
        $this->assertSame(['type' => 'unknown_type'], $properties['association']['default']);
        $this->assertSame(['null'], $properties['nested']['type']);

        // Schemas left empty by the removal keep no keys and must serialize
        // as {} (a schema object), never as [] (a list).
        foreach ([
            $properties['association']['properties']['type'],
            $properties['groupedParameters'],
            $properties['nested']['items'],
        ] as $emptySchema) {
            $this->assertInstanceOf(\ArrayObject::class, $emptySchema);
            $this->assertSame([], array_keys($emptySchema->getArrayCopy()));
            $this->assertSame('{}', json_encode($emptySchema, \JSON_THROW_ON_ERROR));
        }
    }
}
