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


namespace App\State\Mcp;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\DataTables\Filters\PartSearchFilter;
use App\Entity\Parts\Part;
use App\Mcp\DTO\PartSearchInput;
use App\Repository\PartRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

readonly class SearchPartsProcessor implements ProcessorInterface
{
    use McpToolErrorHandling;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {

    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): array|CallToolResult
    {
        if (!$data instanceof PartSearchFilter) {
            return [];
        }

        return $this->runCatchingExpectedErrors(fn(): array => $this->search($data));
    }

    /**
     * @return Part[]
     */
    private function search(PartSearchFilter $data): array
    {
        $limit = ($data instanceof PartSearchInput ? $data->limit : null) ?? AdvancedSearchPartsProcessor::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > AdvancedSearchPartsProcessor::MAX_LIMIT) {
            throw new BadRequestHttpException(sprintf('limit must be between 1 and %d.', AdvancedSearchPartsProcessor::MAX_LIMIT));
        }

        $repository = $this->entityManager->getRepository(Part::class);
        $qb = $repository->createQueryBuilder('part');

        $data->apply($qb);
        $this->addJoins($qb);

        $qb->addGroupBy('part');
        //Always return the same parts, if there are more results than allowed
        $qb->orderBy('part.name', \SortDirection::Ascending)->addOrderBy('part.id', \SortDirection::Ascending);
        $qb->setMaxResults($limit);

        $parts = $qb->getQuery()->getResult();
        $repository->preloadAssociations($parts, PartRepository::SERIALIZED_ASSOCIATIONS);

        return $parts;
    }

    private function addJoins(QueryBuilder $qb): void
    {
        $dql = $qb->getDQL();

        if (str_contains($dql, '_category')) {
            $qb->leftJoin('part.category', '_category');
        }
        if (str_contains($dql, '_storelocations')) {
            $qb->leftJoin('part.partLots', '_partLots');
            $qb->leftJoin('_partLots.storage_location', '_storelocations');
        }
        if (str_contains($dql, '_orderdetails') || str_contains($dql, '_suppliers')) {
            $qb->leftJoin('part.orderdetails', '_orderdetails');
            $qb->leftJoin('_orderdetails.supplier', '_suppliers');
        }
        if (str_contains($dql, '_manufacturer')) {
            $qb->leftJoin('part.manufacturer', '_manufacturer');
        }
        if (str_contains($dql, '_footprint')) {
            $qb->leftJoin('part.footprint', '_footprint');
        }
    }
}
