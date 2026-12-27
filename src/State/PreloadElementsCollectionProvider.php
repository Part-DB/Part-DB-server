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

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Attachments\Attachment;
use App\Entity\Parameters\AbstractParameter;
use App\Repository\DBElementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides the attachments or parameters of the collection endpoints, with the elements they belong to already loaded.
 *
 * API Platform can not do this on its own, as the association to the element is only defined in the
 * subclasses of Attachment and AbstractParameter.
 *
 * @implements ProviderInterface<Attachment|AbstractParameter>
 */
final readonly class PreloadElementsCollectionProvider implements ProviderInterface
{
    /**
     * @param  ProviderInterface<Attachment|AbstractParameter>  $collectionProvider
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.collection_provider')]
        private ProviderInterface $collectionProvider,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $entries = $this->collectionProvider->provide($operation, $uriVariables, $context);

        //The paginator keeps its results, so this does not run its query twice
        $repository = $this->entityManager->getRepository($operation->getClass());
        if (is_iterable($entries) && $repository instanceof DBElementRepository) {
            $repository->preloadElements(iterator_to_array($entries, false));
        }

        return $entries;
    }
}
