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

namespace App\DataTables\Adapters;

use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Helpers\Projects\PlannedBuildPartRow;
use App\Services\ProjectSystem\ProjectPlanningHelper;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\Adapter\AbstractAdapter;
use Omines\DataTablesBundle\Adapter\AdapterQuery;
use Omines\DataTablesBundle\Column\AbstractColumn;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Provides the parts list of a planned build (see ProjectPlanningHelper::getPartRows()) to a datatable. The rows are
 * not entities (they are computed from the plan's reservations, or from the snapshot of a built plan), so they can not
 * be queried with the ORM adapters.
 *
 * The names of the orderable columns have to be the sort keys of getPartRows() ('name', 'storage', 'needed',
 * 'reserved', 'amount'), so that the sorting is done there. The columns get their values from their 'data' (or
 * 'render') callbacks, which receive the PlannedBuildPartRow as context.
 */
final class PlannedBuildPartRowsAdapter extends AbstractAdapter
{
    private ?PlannedBuild $plannedBuild = null;

    public function __construct(
        private readonly ProjectPlanningHelper $planningHelper,
        private readonly EntityManagerInterface $em,
    )
    {
        parent::__construct();
    }

    public function configure(array $options): void
    {
        $resolver = new OptionsResolver();
        $resolver->setRequired('planned_build');
        $resolver->setAllowedTypes('planned_build', PlannedBuild::class);
        $options = $resolver->resolve($options);

        $this->plannedBuild = $options['planned_build'];
    }

    protected function prepareQuery(AdapterQuery $query): void
    {
        if (!$this->plannedBuild instanceof PlannedBuild) {
            throw new \LogicException('The adapter has to be configured with a planned build first!');
        }

        $state = $query->getState();

        $sortBy = 'name';
        $ascending = true;
        foreach ($state->getOrderBy() as [$column, $direction]) {
            $sortBy = $column->getName();
            $ascending = 'desc' !== strtolower($direction);
            //Only sorting by a single column is supported
            break;
        }

        $rows = $this->planningHelper->getPartRows($this->plannedBuild, $sortBy, $ascending);
        $query->setTotalRows(count($rows));

        //Search in the values, not in the rendered HTML of the columns
        $search = mb_strtolower(trim($state->getGlobalSearch()));
        if ('' !== $search) {
            $rows = array_values(array_filter($rows,
                static fn (PlannedBuildPartRow $row): bool => str_contains(mb_strtolower($row->getSearchableText()), $search)));
        }
        $query->setFilteredRows(count($rows));

        //A length of -1 means "show all"
        $length = $state->getLength();
        $rows = array_slice($rows, $state->getStart(), null !== $length && $length > 0 ? $length : null);

        //Load the tags of the shown parts in one query, instead of one query per part while rendering
        $this->em->getRepository(Part::class)->loadTags(array_map(static fn (PlannedBuildPartRow $row): ?Part => $row->part, $rows));

        $query->set('rows', $rows);
    }

    protected function mapPropertyPath(AdapterQuery $query, AbstractColumn $column): ?string
    {
        //The columns get their values from their callbacks
        return null;
    }

    protected function getResults(AdapterQuery $query): \Traversable
    {
        yield from $query->get('rows', []);
    }
}
