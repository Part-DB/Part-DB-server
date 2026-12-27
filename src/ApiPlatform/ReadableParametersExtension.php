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

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Parameters\AbstractParameter;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Restricts the parameters returned by the API list endpoint to the ones of elements the current user is allowed to read.
 * The ParameterVoter only protects single objects. As it decides by the type of the element only, the same can be done
 * in the query, which keeps the pagination correct.
 */
final readonly class ReadableParametersExtension implements QueryCollectionExtensionInterface
{
    public function __construct(private Security $security)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if ($resourceClass !== AbstractParameter::class) {
            return;
        }

        $all = $queryBuilder->getEntityManager()->getClassMetadata(AbstractParameter::class)->discriminatorMap;
        $readable = array_filter($all, fn (string $class): bool => $this->security->isGranted('read', $class));

        if (count($readable) === count($all)) {
            return;
        }

        if ($readable === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $queryBuilder->andWhere($queryBuilder->expr()->orX(
            ...array_map(static fn (string $class): string => $alias.' INSTANCE OF '.$class, array_values($readable))
        ));
    }
}
