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

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * API Platform adds the QueryParameter attributes of a class to all of its operations. This restricts the ones which filter or
 * sort the results to the list endpoints, as they would also be applied to (and documented for) single elements otherwise.
 *
 * Other parameters (like the one to select the returned properties) work for all operations, but are only documented for GET.
 */
#[AsDecorator('api_platform.metadata.resource.metadata_collection_factory')]
final readonly class FilterParametersMetadataFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(private ResourceMetadataCollectionFactoryInterface $decorated)
    {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);

        foreach ($collection as $i => $resource) {
            $operations = $resource->getOperations();
            if ($operations === null) {
                continue;
            }

            foreach ($operations as $name => $operation) {
                if ($operation->getParameters() !== null) {
                    $operations->add($name, $operation->withParameters($this->restrictParameters($operation, $operation->getParameters())));
                }
            }
            $collection[$i] = $resource->withOperations($operations);
        }

        return $collection;
    }

    private function restrictParameters(HttpOperation $operation, Parameters $parameters): Parameters
    {
        $result = [];
        /** @var Parameter $parameter */
        foreach ($parameters as $key => $parameter) {
            if (is_a($parameter->getFilter(), FilterInterface::class, true) && !$operation instanceof CollectionOperationInterface) {
                continue;
            }

            $result[$key] = $operation->getMethod() === 'GET' ? $parameter : $parameter->withOpenApi(false);
        }

        return new Parameters($result);
    }
}
