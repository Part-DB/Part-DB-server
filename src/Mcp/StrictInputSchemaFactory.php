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

namespace App\Mcp;

use ApiPlatform\JsonSchema\Schema;
use ApiPlatform\JsonSchema\SchemaFactoryInterface;
use ApiPlatform\Metadata\McpTool;
use ApiPlatform\Metadata\Operation;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Lets MCP tools reject unknown arguments. Otherwise, a misspelled field would be ignored, while the tool reports success.
 */
#[AsDecorator('api_platform.mcp.json_schema.schema_factory')]
final readonly class StrictInputSchemaFactory implements SchemaFactoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private SchemaFactoryInterface $inner,
    ) {
    }

    public function buildSchema(string $className, string $format = 'json', string $type = Schema::TYPE_OUTPUT, ?Operation $operation = null, ?Schema $schema = null, ?array $serializerContext = null, bool $forceCollection = false): Schema
    {
        $schema = $this->inner->buildSchema($className, $format, $type, $operation, $schema, $serializerContext, $forceCollection);

        if ($type === Schema::TYPE_INPUT && $operation instanceof McpTool) {
            foreach ($this->forbidUnknownProperties($schema->getArrayCopy(false)) as $key => $value) {
                $schema[$key] = $value;
            }
        }

        return $schema;
    }

    private function forbidUnknownProperties(array|\ArrayObject $node): array|\ArrayObject
    {
        if (isset($node['properties'])) {
            $properties = $node['properties'];
            foreach ($properties as $name => $property) {
                $properties[$name] = $this->forbidUnknownProperties($property);
            }
            $node['properties'] = $properties;
            $node['additionalProperties'] = false;
        }

        if (isset($node['items'])) {
            $node['items'] = $this->forbidUnknownProperties($node['items']);
        }

        foreach (['anyOf', 'oneOf'] as $combinator) {
            foreach ($node[$combinator] ?? [] as $i => $member) {
                $node[$combinator][$i] = $this->forbidUnknownProperties($member);
            }
        }

        return $node;
    }
}
