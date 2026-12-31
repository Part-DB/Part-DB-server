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

namespace App\ApiPlatform\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Doctrine\ORM\QueryBuilder;

/**
 * Sorts by one or multiple properties, e.g. ?order[name]=asc&order[id]=desc.
 *
 * Unlike the SortFilter of API Platform, which uses a separate parameter for each property, this applies the properties in the
 * order given by the client, and not in the one they are declared in.
 */
final class MultiSortFilter implements FilterInterface, OpenApiParameterFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    /**
     * @param array<string, string> $aliases The names of the entity properties, for the ones which have another name in the API
     */
    public function __construct(private readonly array $aliases = [])
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'];
        $value = $parameter->getValue();
        if ($value === null || $value === '') {
            return;
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('The property to sort by must be given like %1$s[name]=asc instead of %1$s=name.', $parameter->getKey()));
        }

        $sorted = [];

        foreach ($value as $property => $direction) {
            $direction = match (is_string($direction) ? strtoupper($direction) : $direction) {
                'ASC' => \SortDirection::Ascending,
                'DESC' => \SortDirection::Descending,
                '' => null,
                default => throw new InvalidArgumentException(sprintf('The sort direction of "%s" must be asc or desc.', $property)),
            };
            if (in_array($property, $parameter->getProperties() ?? [], true) && $direction !== null) {
                $queryBuilder->addOrderBy($queryBuilder->getRootAliases()[0].'.'.($this->aliases[$property] ?? $property), $direction);
                $sorted[$property] = $direction;
            }
        }

        //Elements with equal values would have no defined order, so that they could be skipped or repeated between two pages
        if ($sorted !== [] && !isset($sorted['id'])) {
            $queryBuilder->addOrderBy($queryBuilder->getRootAliases()[0].'.id', end($sorted));
        }
    }

    /**
     * @return OpenApiParameter[]
     */
    public function getOpenApiParameters(Parameter $parameter): array
    {
        return array_map(static fn(string $property): OpenApiParameter => new OpenApiParameter(
            name: $parameter->getKey().'['.$property.']', in: 'query', schema: ['type' => 'string', 'enum' => ['asc', 'desc']]
        ), $parameter->getProperties() ?? []);
    }
}
