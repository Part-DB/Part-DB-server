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
use Brick\Math\BigNumber;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ObjectType;

/**
 * Documents decimal numbers (e.g. prices) like the BigNumberNormalizer handles them: They are returned as string to not lose
 * precision, and can be passed as string or number. Otherwise, they would be documented as an object.
 *
 * The priority must be higher than the one of API Platform's factory, which creates the schema of the property (10).
 */
#[AsDecorator('api_platform.metadata.property.metadata_factory', priority: 15)]
final readonly class BigNumberPropertyMetadataFactory implements PropertyMetadataFactoryInterface
{
    public function __construct(private PropertyMetadataFactoryInterface $decorated)
    {
    }

    public function create(string $resourceClass, string $property, array $options = []): ApiProperty
    {
        $metadata = $this->decorated->create($resourceClass, $property, $options);
        $type = $metadata->getNativeType();

        if (!isset($options['schema_type']) || $type === null
            || !$type->isSatisfiedBy(static fn(Type $t): bool => $t instanceof ObjectType && is_a($t->getClassName(), BigNumber::class, true))) {
            return $metadata;
        }

        $types = $options['schema_type'] === Schema::TYPE_INPUT ? ['string', 'number'] : ['string'];
        if ($type->isNullable()) {
            $types[] = 'null';
        }

        return $metadata->withSchema(($metadata->getSchema() ?? []) + [
            'type' => count($types) === 1 ? $types[0] : $types,
            'example' => '12.50',
        ]);
    }
}
