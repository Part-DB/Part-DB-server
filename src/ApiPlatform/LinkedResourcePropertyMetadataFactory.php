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

namespace App\ApiPlatform;

use ApiPlatform\JsonSchema\Schema;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\Util\TypeHelper;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Parts\PartAssociation;
use App\Serializer\APIPlatform\LinkedResourceDenormalizer;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\ObjectType;

/**
 * Documents that linked elements (e.g. the footprint of a part) must be passed as IRI, when writing an element.
 * Otherwise, the documentation would contain them as nested objects, which are rejected by the LinkedResourceDenormalizer.
 * It also documents the short form of the parts in associations, see PartAssociationNormalizer.
 * This only changes the schemas of the documentation, and not how requests are handled.
 *
 * The priority must be between the ones of API Platform's factories, which determine if a property is written as nested
 * object (30), and which create its schema based on that (10).
 */
#[AsDecorator('api_platform.metadata.property.metadata_factory', priority: 15)]
final readonly class LinkedResourcePropertyMetadataFactory implements PropertyMetadataFactoryInterface
{
    public function __construct(
        private PropertyMetadataFactoryInterface $decorated,
        private ResourceClassResolverInterface $resourceClassResolver,
    ) {
    }

    public function create(string $resourceClass, string $property, array $options = []): ApiProperty
    {
        $metadata = $this->decorated->create($resourceClass, $property, $options);
        $type = $metadata->getNativeType();

        if ($resourceClass === PartAssociation::class && in_array($property, ['owner', 'other'], true)
            && in_array('part:read', (array) ($options['serializer_groups'] ?? []), true)) {
            return $metadata->withRequired(false)->withSchema([
                'type' => 'object',
                'description' => 'The associated part. Omitted, if it is the part containing this association.',
                'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
            ]);
        }

        if (($options['schema_type'] ?? null) !== Schema::TYPE_INPUT || $type === null
            || in_array($property, LinkedResourceDenormalizer::OWNED_ATTRIBUTES, true)) {
            return $metadata;
        }

        $valueType = $type->isSatisfiedBy(static fn(Type $t): bool => $t instanceof CollectionType)
            ? TypeHelper::getCollectionValueType($type) : $type;

        if ($valueType?->isSatisfiedBy(fn(Type $t): bool => $t instanceof ObjectType && $this->resourceClassResolver->isResourceClass($t->getClassName()))) {
            return $metadata->withWritableLink(false);
        }

        //The owner of an attachment or parameter can have different types, so the property has the type of a base class,
        //which is not a resource itself
        if ($type === $valueType && $type->isSatisfiedBy(static fn(Type $t): bool => $t instanceof ObjectType && is_a($t->getClassName(), AbstractDBElement::class, true))) {
            return $metadata->withSchema(($metadata->getSchema() ?? []) + [
                'type' => $type->isNullable() ? ['string', 'null'] : 'string',
                'format' => 'iri-reference',
                'example' => 'https://example.com/',
            ]);
        }

        return $metadata;
    }
}
