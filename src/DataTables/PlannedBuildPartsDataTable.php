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

namespace App\DataTables;

use App\DataTables\Adapters\PlannedBuildPartRowsAdapter;
use App\DataTables\Column\HTMLColumn;
use App\DataTables\Column\RowClassColumn;
use App\DataTables\Column\TagsColumn;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Helpers\Projects\PlannedBuildPartRow;
use App\Services\EntityURLGenerator;
use App\Services\Formatters\AmountFormatter;
use App\Services\Trees\StructuralElementPathCache;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableTypeInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The parts list on the info page of a planned build: the parts it needs, how much of them is needed, and how much
 * is reserved (while planned) or was consumed (once built), including the lots it comes from.
 */
final readonly class PlannedBuildPartsDataTable implements DataTableTypeInterface
{
    public function __construct(
        private TranslatorInterface $translator,
        private EntityURLGenerator $entityURLGenerator,
        private AmountFormatter $amountFormatter,
        private StructuralElementPathCache $pathCache,
    ) {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('planned_build');
        $resolver->setAllowedTypes('planned_build', PlannedBuild::class);
    }

    public function configure(DataTable $dataTable, array $options): void
    {
        /*************************************************************************************************************
         * Avoid using render, as it has no escaping, and is a potential security risk. Use data on TextColumn or the
         * HTMLColumn, if necessary
         ************************************************************************************************************/

        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $options = $resolver->resolve($options);

        /** @var PlannedBuild $plannedBuild */
        $plannedBuild = $options['planned_build'];
        $isPlanned = PlannedBuildStatus::PLANNED === $plannedBuild->getStatus();
        $isCancelled = PlannedBuildStatus::CANCELLED === $plannedBuild->getStatus();

        //Red: can currently not be provided by the stock. Yellow: not fully reserved yet (but stock is available).
        $dataTable->add('row_color', RowClassColumn::class, [
            'render' => static fn ($value, PlannedBuildPartRow $row): string => match (true) {
                $row->missing => 'table-danger',
                $isPlanned && $row->reserved < $row->needed => 'table-warning',
                default => '',
            },
        ]);

        //The column names are the sort keys of ProjectPlanningHelper::getPartRows(), see PlannedBuildPartRowsAdapter
        $dataTable
            ->add('name', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.name'),
                'orderable' => true,
                'data' => $this->renderName(...),
            ])
            ->add('storage', HTMLColumn::class, [
                'label' => $this->translator->trans('part_lots.storage_location'),
                'orderable' => true,
                'data' => fn (PlannedBuildPartRow $row): string => $this->renderLots($row, $isPlanned, $isCancelled),
            ])
            ->add('needed', HTMLColumn::class, [
                'label' => $this->translator->trans('planned_build.info.needed'),
                'orderable' => true,
                'className' => 'text-end',
                'data' => fn (PlannedBuildPartRow $row): string => $this->formatAmount($row, $row->needed),
            ]);

        //A cancelled plan neither reserves nor consumed anything
        if (!$isCancelled) {
            $dataTable->add('reserved', HTMLColumn::class, [
                'label' => $this->translator->trans($isPlanned ? 'planned_build.info.reserved_amount' : 'planned_build.info.consumed_amount'),
                'orderable' => true,
                'className' => 'text-end',
                'data' => fn (PlannedBuildPartRow $row): string => $this->formatAmount($row, $row->reserved),
            ]);
        }

        $dataTable->add('amount', HTMLColumn::class, [
            'label' => $this->translator->trans('part_lots.amount'),
            'orderable' => true,
            'className' => 'text-end',
            //The current stock is always shown in the current unit of the part
            'data' => fn (PlannedBuildPartRow $row): string => null !== $row->stock
                ? htmlspecialchars($this->amountFormatter->format($row->stock, $row->part?->getPartUnit()))
                : '-',
        ]);

        //Can be shown with the column visibility button
        $dataTable->add('tags', TagsColumn::class, [
            'label' => $this->translator->trans('part.table.tags'),
            'visible' => false,
            'orderable' => false,
            'data' => static fn (PlannedBuildPartRow $row): array => $row->part?->getSortedTagEntities() ?? [],
        ]);

        $dataTable->addOrderBy('name', DataTable::SORT_ASCENDING);

        $dataTable->createAdapter(PlannedBuildPartRowsAdapter::class, [
            'planned_build' => $plannedBuild,
        ]);
    }

    private function renderName(PlannedBuildPartRow $row): string
    {
        if (null !== $row->part) {
            $html = sprintf('<a href="%s">%s</a>', $this->entityURLGenerator->infoURL($row->part), htmlspecialchars($row->partName));
        } else {
            $html = sprintf('%s <span class="badge text-bg-secondary">%s</span>', htmlspecialchars($row->partName),
                htmlspecialchars($this->translator->trans('planned_build.info.part_deleted')));
        }

        if (null !== $row->bomEntryName && '' !== $row->bomEntryName) {
            $html .= sprintf(' <small class="text-muted">(%s)</small>', htmlspecialchars($row->bomEntryName));
        }

        $mountnames = array_filter(array_map('trim', explode(',', $row->mountnames)), static fn (string $name): bool => '' !== $name);
        if ([] !== $mountnames) {
            $html .= '<br>';
            foreach ($mountnames as $mountname) {
                $html .= sprintf('<span class="badge bg-secondary badge-secondary">%s</span> ', htmlspecialchars($mountname));
            }
        }

        return $html;
    }

    private function renderLots(PlannedBuildPartRow $row, bool $isPlanned, bool $isCancelled): string
    {
        if ([] === $row->lots) {
            if (null !== $row->part && $row->part->getPartLots()->isEmpty() && !$isCancelled) {
                return sprintf('<small class="text-muted">%s</small>', htmlspecialchars($this->translator->trans('planned_build.info.no_lots')));
            }

            return '<span class="text-muted">-</span>';
        }

        $html = '';
        foreach ($row->lots as $lot) {
            $html .= '<div>';
            if (null !== $lot['storage_location']) {
                $html .= sprintf('<small><a href="%s" title="%s">%s</a></small>',
                    $this->entityURLGenerator->listPartsURL($lot['storage_location']),
                    htmlspecialchars($this->pathCache->getFullPath($lot['storage_location'])),
                    htmlspecialchars($lot['storage_location']->getName()));
            } elseif (null !== $lot['storage_location_name'] && '' !== $lot['storage_location_name']) {
                $html .= sprintf('<small>%s</small>', htmlspecialchars($lot['storage_location_name']));
            }
            if ('' !== $lot['name']) {
                $html .= sprintf(' (<small>%s</small>)', htmlspecialchars($lot['name']));
            }
            $html .= sprintf(' <small class="text-muted">&times; %s</small>', $this->formatAmount($row, $lot['amount']));

            //Warnings about the stock only matter while the plan still relies on it
            if ($isPlanned && $lot['over_committed']) {
                $html .= sprintf(' <i class="fa-solid fa-triangle-exclamation fa-fw text-danger" title="%s"></i>',
                    htmlspecialchars($this->translator->trans('part_lots.available_amount.negative_hint')));
            }
            if ($isPlanned && $lot['unusable']) {
                $html .= sprintf(' <i class="fa-solid fa-ban fa-fw text-danger" title="%s"></i>',
                    htmlspecialchars($this->translator->trans('planned_build.info.lot_unusable_hint')));
            }
            $html .= '</div>';
        }

        return $html;
    }

    /**
     * Formats a needed, reserved/consumed or lot amount of the row (built plans keep the unit they were recorded in).
     */
    private function formatAmount(PlannedBuildPartRow $row, float $amount): string
    {
        return htmlspecialchars($this->amountFormatter->format($amount, $row->part?->getPartUnit(), $row->amountFormat));
    }
}
