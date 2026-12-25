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


namespace App\ApiPlatform;

use ApiPlatform\JsonSchema\DefinitionNameFactoryInterface;
use ApiPlatform\JsonSchema\Schema;
use ApiPlatform\JsonSchema\SchemaFactory;
use ApiPlatform\Metadata\Operation;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Contracts\Service\ResetInterface;

use function Symfony\Component\String\u;

/**
 * The openapi_definition_name of a resource is inherited by all schemas nested inside of it, even though these are built
 * with the serializer groups of the outer resource. Such a schema can take the name of the schema of a resource's own
 * endpoint (e.g. "PartLot-Standalone-Read"), so that the documentation of this endpoint lists the wrong properties.
 * This decorator adds the outer resource to the name of nested schemas (e.g. "Category-Read.in-Parameter").
 *
 * The JSON:API schema factory also builds plain JSON schemas without any groups as intermediate step. The
 * openapi_definition_name is ignored for them, so that they do not replace the schemas used by the JSON format.
 * @see \App\Tests\ApiPlatform\ResourceDefinitionNameFactoryTest
 */
#[AsDecorator('api_platform.json_schema.definition_name_factory')]
final readonly class ResourceDefinitionNameFactory implements DefinitionNameFactoryInterface, ResetInterface
{
    public function __construct(private DefinitionNameFactoryInterface $decorated)
    {
    }

    public function create(string $className, string $format = 'json', ?string $inputOrOutputClass = null, ?Operation $operation = null, array $serializerContext = []): string
    {
        $definitionName = $serializerContext[SchemaFactory::OPENAPI_DEFINITION_NAME] ?? null;

        if ($definitionName !== null) {
            if (array_key_exists(AbstractNormalizer::GROUPS, $serializerContext) && $serializerContext[AbstractNormalizer::GROUPS] === null) {
                //Only the intermediate JSON schemas can collide, the names of the JSON:API schemas contain the format
                if (in_array($format, ['json', 'merge-patch+json'], true)) {
                    unset($serializerContext[SchemaFactory::OPENAPI_DEFINITION_NAME]);
                }
            } elseif (!$this->hasOwnGroups($operation, $serializerContext)) {
                $serializerContext[SchemaFactory::OPENAPI_DEFINITION_NAME] = self::nestedDefinitionName($definitionName, (array) ($serializerContext[AbstractNormalizer::GROUPS] ?? []));
            }
        }

        return $this->decorated->create($className, $format, $inputOrOutputClass, $operation, $serializerContext);
    }

    /**
     * Returns the definition name for a schema nested in a resource with the given serializer groups. The first group
     * identifies the outer resource, e.g. "part_lot:read" becomes "PartLot".
     * @param  string[]  $groups
     */
    public static function nestedDefinitionName(string $definitionName, array $groups): string
    {
        $outer = u(explode(':', (string) reset($groups))[0])->camel()->title()->toString();

        return $outer === '' ? $definitionName : $definitionName.'.in-'.$outer;
    }

    private function hasOwnGroups(?Operation $operation, array $serializerContext): bool
    {
        //Without an operation the class is not a resource, and always uses the groups of the outer resource
        if ($operation === null) {
            return false;
        }

        $ownContext = ($serializerContext['schema_type'] ?? Schema::TYPE_OUTPUT) === Schema::TYPE_INPUT
            ? $operation->getDenormalizationContext()
            : $operation->getNormalizationContext();

        return ($ownContext[AbstractNormalizer::GROUPS] ?? null) === ($serializerContext[AbstractNormalizer::GROUPS] ?? null);
    }

    public function reset(): void
    {
        //The kernel.reset tag of the decorated service is moved to this decorator, so we have to pass it on
        if ($this->decorated instanceof ResetInterface) {
            $this->decorated->reset();
        }
    }
}
