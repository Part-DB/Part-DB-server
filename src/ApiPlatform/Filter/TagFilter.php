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
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Entity\Parts\Tag;
use Doctrine\ORM\QueryBuilder;

/**
 * Filters parts by a tag: only the parts which have the tag with the given name (compared case-insensitively) are
 * returned. Tags are entities of their own, which are exposed as list of names in the "tags" property of a part.
 */
final class TagFilter implements FilterInterface, OpenApiParameterFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $value = $context['parameter']->getValue();
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('The value of the filter "%s" must be a string.', $context['parameter']->getKey()));
        }
        $rootAlias = $queryBuilder->getRootAliases()[0];
        $tagAlias = $queryNameGenerator->generateJoinAlias('tag');
        $parameter = $queryNameGenerator->generateParameterName('tags');

        $queryBuilder->andWhere(sprintf('EXISTS (SELECT %1$s FROM %2$s %1$s WHERE %1$s MEMBER OF %3$s.tagEntities AND %1$s.nameKey = :%4$s)',
            $tagAlias, Tag::class, $rootAlias, $parameter));
        $queryBuilder->setParameter($parameter, Tag::nameKey($value));
    }

    public function getOpenApiParameters(Parameter $parameter): OpenApiParameter
    {
        return new OpenApiParameter(name: $parameter->getKey(), in: 'query', description: 'Filter for tags of a part', schema: ['type' => 'string']);
    }
}
