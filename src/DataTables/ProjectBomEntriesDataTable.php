<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

use App\DataTables\Adapters\TwoStepORMAdapter;
use App\DataTables\Column\EntityColumn;
use App\DataTables\Column\EnumColumn;
use App\DataTables\Column\HTMLColumn;
use App\DataTables\Column\IconLinkColumn;
use App\DataTables\Column\LocaleDateTimeColumn;
use App\DataTables\Column\MarkdownColumn;
use App\DataTables\Column\TagsColumn;
use App\DataTables\Helpers\PartDataTableHelper;
use App\Doctrine\Helpers\FieldHelper;
use App\Entity\Parts\ManufacturingStatus;
use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Services\EntityURLGenerator;
use App\Services\Formatters\AmountFormatter;
use App\Services\Formatters\MoneyFormatter;
use App\Services\ProjectSystem\ProjectBuildHelper;
use App\Settings\BehaviorSettings\BomTableColumns;
use App\Settings\BehaviorSettings\TableSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Omines\DataTablesBundle\Adapter\Doctrine\ORM\SearchCriteriaProvider;
use Omines\DataTablesBundle\Column\TextColumn;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableTypeInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ProjectBomEntriesDataTable implements DataTableTypeInterface
{
    public function __construct(
        protected EntityURLGenerator $entityURLGenerator,
        protected TranslatorInterface $translator,
        protected AmountFormatter $amountFormatter,
        protected PartDataTableHelper $partDataTableHelper,
        protected ProjectBuildHelper $projectBuildHelper,
        protected MoneyFormatter $moneyFormatter,
        protected Security $security,
        protected UrlGeneratorInterface $urlGenerator,
        protected TableSettings $tableSettings,
    ) {
    }

    /**
     * Returns true, if the given column is shown by default (as configured in the table settings).
     */
    private function isVisibleByDefault(BomTableColumns $column): bool
    {
        return in_array($column, $this->tableSettings->bomDefaultColumns, true);
    }


    public function configure(DataTable $dataTable, array $options): void
    {
        /*************************************************************************************************************
         * Avoid using render, as it has no escaping, and is a potential security risk. Use data on TextColumn or the
         * HTMLColumn, if necessary
         ************************************************************************************************************/

        $dataTable
            //->add('select', SelectColumn::class)
            ->add('picture', HTMLColumn::class, [
                'label' => '',
                'className' => 'no-colvis',
                'data' => function (ProjectBOMEntry $context) {
                    if(!$context->getPart() instanceof Part) {
                        return '';
                    }
                    return $this->partDataTableHelper->renderPicture($context->getPart());
                },
            ])

            ->add('id', TextColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::ID),
                'label' => $this->translator->trans('part.table.id'),
            ])
            ->add('quantity', TextColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::QUANTITY),
                'label' => $this->translator->trans('project.bom.quantity'),
                'className' => 'text-center',
                'orderField' => 'bom_entry.quantity',
                'data' => function (ProjectBOMEntry $context): float|string {
                    //If we have a non-part entry, only show the rounded quantity
                    if (!$context->getPart() instanceof Part) {
                        return round($context->getQuantity());
                    }
                    //Otherwise use the unit of the part to format the quantity
                    return $this->amountFormatter->format($context->getQuantity(), $context->getPart()->getPartUnit());
                },
            ])
            ->add('partId', TextColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::PART_ID),
                'label' => $this->translator->trans('project.bom.part_id'),
                'orderField' => 'part.id',
                'data' => function (ProjectBOMEntry $context) {
                    return $context->getPart() instanceof Part ? (string) $context->getPart()->getId() : '';
                },
            ])
            ->add('name', HTMLColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::NAME),
                'label' => $this->translator->trans('part.table.name'),
                'orderField' => 'NATSORT(part.name)',
                'data' => function (ProjectBOMEntry $context) {
                    if(!$context->getPart() instanceof Part) {
                        return htmlspecialchars((string) $context->getName());
                    }

                    //Part exists if we reach this point

                    $tmp = $this->partDataTableHelper->renderName($context->getPart());
                    if($context->getName() !== null && $context->getName() !== '') {
                        $tmp .= '<br><b>'.htmlspecialchars($context->getName()).'</b>';
                    }
                    return $tmp;
                },
            ])
            ->add('ipn', TextColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::IPN),
                'label' => $this->translator->trans('part.table.ipn'),
                'orderField' => 'NATSORT(part.ipn)',
                'data' => fn (ProjectBOMEntry $context) => $context->getPart()?->getIpn()
            ])
            ->add('description', MarkdownColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::DESCRIPTION),
                'label' => $this->translator->trans('part.table.description'),
                'data' => function (ProjectBOMEntry $context) {
                    if($context->getPart() instanceof Part) {
                        return $context->getPart()->getDescription();
                    }
                    //For non-part BOM entries show the comment field
                    return $context->getComment();
                },
            ])


            ->add('category', EntityColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::CATEGORY),
                'label' => $this->translator->trans('part.table.category'),
                'property' => 'part.category',
                'orderField' => 'NATSORT(category.name)'
            ])
            ->add('footprint', EntityColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::FOOTPRINT),
                'property' => 'part.footprint',
                'label' => $this->translator->trans('part.table.footprint'),
                'orderField' => 'NATSORT(footprint.name)'
            ])

            ->add('manufacturer', EntityColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::MANUFACTURER),
                'property' => 'part.manufacturer',
                'label' => $this->translator->trans('part.table.manufacturer'),
                'orderField' => 'NATSORT(manufacturer.name)'
            ])

            ->add('manufacturing_status', EnumColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::MANUFACTURING_STATUS),
                'label' => $this->translator->trans('part.table.manufacturingStatus'),
                'data' => static fn(ProjectBOMEntry $context): ?ManufacturingStatus => $context->getPart()?->getManufacturingStatus(),
                'orderField' => 'part.manufacturing_status',
                'class' => ManufacturingStatus::class,
                'render' => function (?ManufacturingStatus $status, ProjectBOMEntry $context): string {
                    if ($status === null) {
                        return '';
                    }

                    return $this->translator->trans($status->toTranslationKey());
                },
            ])

            ->add('partCustomState', HTMLColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::CUSTOM_PART_STATE),
                'label' => $this->translator->trans('part.table.partCustomState'),
                'orderField' => 'NATSORT(partCustomState.name)',
                'data' => fn (ProjectBOMEntry $context): string
                    => $this->partDataTableHelper->renderPartCustomState($context->getPart()?->getPartCustomState()),
            ])

            ->add('supplier_available_amount', HTMLColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::SUPPLIER_AVAILABLE_AMOUNT),
                'label' => $this->translator->trans('part.table.supplier_available_amount'),
                //The stock is spread over the orderdetails of the part, so it can not be sorted by in the database
                'orderable' => false,
                'data' => function (ProjectBOMEntry $context): string {
                    $part = $context->getPart();

                    return $part === null ? '' : $this->partDataTableHelper->renderSupplierAvailableAmount($part);
                },
            ])

            ->add('mountnames', HTMLColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::MOUNTNAMES),
                'label' => 'project.bom.mountnames',
                'data' => function (ProjectBOMEntry $context) {
                    $html = '';

                    foreach (explode(',', $context->getMountnames()) as $mountname) {
                        $html .= sprintf('<span class="badge badge-secondary bg-secondary">%s</span> ', htmlspecialchars($mountname));
                    }
                    return $html;
                },
            ])

            ->add('instockAmount', HTMLColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::INSTOCK_AMOUNT),
                'label' => 'project.bom.instockAmount',
                'data' => function (ProjectBOMEntry $context) {
                    if ($context->getPart() !== null) {
                        return $this->partDataTableHelper->renderAmount($context->getPart());
                    }

                    return '';
                },
            ])
            ->add('storelocation', HTMLColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::STORAGE_LOCATION),
                'label' => $this->translator->trans('part.table.storeLocations'),
                //We need to use a aggregate function to get the first store location, as we have a one-to-many relation
                'orderField' => 'NATSORT(MIN(_storelocations.name))',
                'data' => function (ProjectBOMEntry $context) {
                    if ($context->getPart() !== null) {
                        return $this->partDataTableHelper->renderStorageLocations($context->getPart());
                    }

                    return '';
                },
            ])
            ->add('price', TextColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::PRICE),
                'label' => 'project.bom.price',
                'data' => function (ProjectBOMEntry $context) {
                    $price = $this->projectBuildHelper->getEntryUnitPrice($context);
                    return $this->moneyFormatter->format($price->toScale(2, RoundingMode::Up)->toFloat(), null, 2, true);
                },
            ])
            ->add('ext_price', TextColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::EXT_PRICE),
                'label' => 'project.bom.ext_price',
                'data' => function (ProjectBOMEntry $context) {
                    $price = $this->projectBuildHelper->getEntryUnitPrice($context);
                    return $this->moneyFormatter->format(
                        $price->multipliedBy(BigDecimal::fromFloatShortest($context->getQuantity()))
                            ->toScale(2, RoundingMode::Up)->toFloat(),
                        null,
                        2,
                        true
                    );
                },
            ])

            ->add('addedDate', LocaleDateTimeColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::ADDED_DATE),
                'label' => $this->translator->trans('part.table.addedDate'),
            ])
            ->add('lastModified', LocaleDateTimeColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::LAST_MODIFIED),
                'label' => $this->translator->trans('part.table.lastModified'),
            ])
            //Added after the existing sortable columns, as the browsers save the ordering by the column index
            ->add('comment', MarkdownColumn::class, [
                'visible' => $this->isVisibleByDefault(BomTableColumns::COMMENT),
                'label' => $this->translator->trans('project.bom.comment'),
                //For non-part BOM entries the comment is already shown as description
                'data' => fn (ProjectBOMEntry $context) => $context->getPart() instanceof Part ? $context->getComment() : '',
            ])
            //Added at the end, as the browsers save the ordering by the column index
            ->add('tags', TagsColumn::class, [
                'label' => $this->translator->trans('part.table.tags'),
                'visible' => $this->isVisibleByDefault(BomTableColumns::TAGS),
                'orderField' => PartsDataTable::TAGS_ORDER_DQL,
                'data' => static fn (ProjectBOMEntry $context): array => $context->getPart()?->getSortedTagEntities() ?? [],
            ])
            ->add('edit', IconLinkColumn::class, [
                'label' => $this->translator->trans('part.table.edit'),
                'className' => 'no-colvis no-export',
                'href' => fn(mixed $value, ProjectBOMEntry $context): string => $this->urlGenerator->generate(
                    'project_bom_entry_edit',
                    ['id' => $options['project']->getId(), 'bomEntry' => $context->getId()]
                ),
                'disabled' => fn(mixed $value, ProjectBOMEntry $context): bool => !$this->security->isGranted('edit', $context),
                'title' => $this->translator->trans('part.table.edit.title'),
            ])
        ;

        $dataTable->addOrderBy('name', DataTable::SORT_ASCENDING);

        $dataTable->createAdapter(TwoStepORMAdapter::class, [
            'entity' => ProjectBOMEntry::class,
            'hydrate' => AbstractQuery::HYDRATE_OBJECT,
            'filter_query' => function (QueryBuilder $builder) use ($options): void {
                $this->getFilterQuery($builder, $options);
            },
            'detail_query' => $this->getDetailQuery(...),
            'post_detail_query' => $this->fetchTags(...),
            'criteria' => [
                function (QueryBuilder $builder) use ($options): void {
                    $this->buildCriteria($builder, $options);
                },
                new SearchCriteriaProvider(),
            ],
        ]);
    }

    private function getFilterQuery(QueryBuilder $builder, array $options): void
    {
        $builder
            ->select('bom_entry.id')
            ->from(ProjectBOMEntry::class, 'bom_entry')
            ->leftJoin('bom_entry.part', 'part')
            ->leftJoin('part.category', 'category')
            ->leftJoin('part.partLots', '_partLots')
            ->leftJoin('_partLots.storage_location', '_storelocations')
            ->leftJoin('part.footprint', 'footprint')
            ->leftJoin('part.manufacturer', 'manufacturer')
            ->leftJoin('part.partCustomState', 'partCustomState')
            ->where('bom_entry.project = :project')
            ->setParameter('project', $options['project'])
            ->addGroupBy('bom_entry')
            ->addGroupBy('part')
            ->addGroupBy('category')
            ->addGroupBy('footprint')
            ->addGroupBy('manufacturer')
            ->addGroupBy('partCustomState')
        ;
    }

    private function getDetailQuery(QueryBuilder $builder, array $filter_results): void
    {
        $ids = array_map(static fn (array $row) => $row['id'], $filter_results);
        if ($ids === []) {
            $ids = [-1];
        }

        $builder
            ->select('bom_entry')
            ->addSelect('part')
            ->addSelect('category')
            ->addSelect('partLots')
            ->addSelect('storelocations')
            ->addSelect('footprint')
            ->addSelect('manufacturer')
            ->addSelect('partCustomState')
            ->addSelect('orderdetails')
            ->from(ProjectBOMEntry::class, 'bom_entry')
            ->leftJoin('bom_entry.part', 'part')
            ->leftJoin('part.category', 'category')
            ->leftJoin('part.partLots', 'partLots')
            ->leftJoin('partLots.storage_location', 'storelocations')
            ->leftJoin('part.footprint', 'footprint')
            ->leftJoin('part.manufacturer', 'manufacturer')
            ->leftJoin('part.partCustomState', 'partCustomState')
            ->leftJoin('part.orderdetails', 'orderdetails')
            ->where('bom_entry.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->addGroupBy('bom_entry')
            ->addGroupBy('part')
            ->addGroupBy('partLots')
            ->addGroupBy('category')
            ->addGroupBy('storelocations')
            ->addGroupBy('footprint')
            ->addGroupBy('manufacturer')
            ->addGroupBy('partCustomState')
            ->addGroupBy('orderdetails')

            ->setHint(Query::HINT_READ_ONLY, true)
            ->setHint(Query::HINT_FORCE_PARTIAL_LOAD, false)
        ;

        FieldHelper::addOrderByFieldParam($builder, 'bom_entry.id', 'ids');
    }

    /**
     * Loads the tags (with their parents, which give the color) of the parts of the fetched BOM entries in one query.
     * Doctrine hydrates them into the already managed parts, so no lazy loading is needed while rendering.
     * @param  ProjectBOMEntry[]  $entries
     */
    private function fetchTags(EntityManagerInterface $em, array $entries): void
    {
        $parts = array_values(array_filter(array_map(static fn (ProjectBOMEntry $entry): ?Part => $entry->getPart(), $entries)));
        if ($parts === []) {
            return;
        }

        $em->createQueryBuilder()
            ->select('PARTIAL part.{id}', 'tagEntities', 'tagParent')
            ->from(Part::class, 'part')
            ->leftJoin('part.tagEntities', 'tagEntities')
            ->leftJoin('tagEntities.parent', 'tagParent')
            ->where('part IN (:parts)')
            ->setParameter('parts', $parts)
            ->getQuery()
            ->setHint(Query::HINT_READ_ONLY, true)
            ->getResult();
    }

    private function buildCriteria(QueryBuilder $builder, array $options): void
    {

    }
}
