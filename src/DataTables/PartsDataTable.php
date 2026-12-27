<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\DataTables;

use App\DataTables\Adapters\TwoStepORMAdapter;
use App\DataTables\Column\EntityColumn;
use App\DataTables\Column\EnumColumn;
use App\DataTables\Column\HTMLColumn;
use App\DataTables\Column\IconLinkColumn;
use App\DataTables\Column\LocaleDateTimeColumn;
use App\DataTables\Column\MarkdownColumn;
use App\DataTables\Column\PartAttachmentsColumn;
use App\DataTables\Column\PrettyBoolColumn;
use App\DataTables\Column\RowClassColumn;
use App\DataTables\Column\SelectColumn;
use App\DataTables\Column\SIUnitNumberColumn;
use App\DataTables\Column\TagsColumn;
use App\DataTables\Filters\PartFilter;
use App\DataTables\Filters\PartSearchFilter;
use App\DataTables\Helpers\ColumnSortHelper;
use App\DataTables\Helpers\PartDataTableHelper;
use App\Doctrine\Functions\SiValueSort;
use App\Doctrine\Helpers\FieldHelper;
use App\Entity\Parts\ManufacturingStatus;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Tag;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\ProjectSystem\Project;
use App\Services\EntityURLGenerator;
use App\Services\Formatters\AmountFormatter;
use App\Settings\BehaviorSettings\TableSettings;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Omines\DataTablesBundle\Adapter\Doctrine\ORM\SearchCriteriaProvider;
use Omines\DataTablesBundle\Column\TextColumn;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableTypeInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class PartsDataTable implements DataTableTypeInterface
{
    /**
     * DQL to sort by the shown lead time of the manufacturer: the entered lead time (in weeks) has priority over the
     * lead times (in days) stated by the not obsolete suppliers. The leading expression keeps the parts without a lead
     * time at the end.
     * The median of the lead times of the suppliers is shown (see Part::getSuppliersLeadTimeDays()), which DQL cannot
     * calculate portably, so the average is used as an approximation to sort by.
     * The orderdetails are read in subqueries: joining them would repeat the rows counted by other filters (like the
     * number of lots), and a filter for a supplier would change the lead times.
     * Needs the part joined as part, and addManufacturerLeadTimeOrder() called for the query.
     */
    public const MANUFACTURER_LEAD_TIME_ORDER_DQL = 'CASE WHEN part.manufacturerLeadTimeWeeks IS NOT NULL '
        . 'OR EXISTS (SELECT _leadTime1 FROM ' . Orderdetail::class . ' _leadTime1 WHERE _leadTime1.part = part.id '
        . 'AND _leadTime1.obsolete = false AND _leadTime1.lead_time_days IS NOT NULL) THEN 0 ELSE 1 END, '
        . 'manufacturerLeadTimeOrder';

    public const LENGTH_MENU = [[10, 25, 50, 100, 250, 500, -1], [10, 25, 50, 100, 250, 500, "All"]];

    public function __construct(
        private EntityURLGenerator $urlGenerator,
        private TranslatorInterface $translator,
        private AmountFormatter $amountFormatter,
        private PartDataTableHelper $partDataTableHelper,
        private Security $security,
        private ColumnSortHelper $csh,
        private TableSettings $tableSettings,
    ) {
    }

    public function configureOptions(OptionsResolver $optionsResolver): void
    {
        $optionsResolver->setDefaults([
            'filter' => null,
            'search' => null,
            //The initial ordering of the table as [column name, direction], null orders by the name
            'order' => null,
        ]);

        $optionsResolver->setAllowedTypes('filter', [PartFilter::class, 'null']);
        $optionsResolver->setAllowedTypes('search', [PartSearchFilter::class, 'null']);
        $optionsResolver->setAllowedTypes('order', ['array', 'null']);
    }

    public function configure(DataTable $dataTable, array $options): void
    {
        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $options = $resolver->resolve($options);

        /*************************************************************************************************************
         * When adding columns here, add them also to PartTableColumns enum, to make them configurable in the settings!
         *************************************************************************************************************/

        /*************************************************************************************************************
         * Avoid using render, as it has no escaping, and is a potential security risk. Use data on TextColumn or the
         * HTMLColumn, if necessary
         ************************************************************************************************************/

        $this->csh
            //Color the table rows depending on the review and favorite status
            ->add('row_color', RowClassColumn::class, [
                'render' => function ($value, Part $context): string {
                    if ($context->isNeedsReview()) {
                        return 'table-secondary';
                    }
                    if ($context->isFavorite()) {
                        return 'table-info';
                    }

                    return ''; //Default coloring otherwise
                },
            ], visibility_configurable: false)
            ->add('select', SelectColumn::class, visibility_configurable: false)
            ->add('picture', HTMLColumn::class, [
                'label' => '',
                'className' => 'no-colvis',
                'data' => fn(Part $context) => $this->partDataTableHelper->renderPicture($context),
            ], visibility_configurable: false)
            ->add('name', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.name'),
                'data' => fn(Part $context) => $this->partDataTableHelper->renderName($context),
                'orderField' => 'NATSORT(part.name)'
            ])
            ->add('si_value', TextColumn::class, [
                'label' => $this->translator->trans('part.table.si_value'),
                'data' => function (Part $context): string {
                    $siValue = SiValueSort::sqliteSiValue($context->getName());
                    if ($siValue !== null) {
                        //Output it as scientific number with a big E
                        return sprintf('%G', $siValue);
                    }
                    return '';
                },
                'orderField' => 'SI_VALUE_SORT(part.name)',
            ])
            ->add('id', TextColumn::class, [
                'label' => $this->translator->trans('part.table.id'),
            ])
            ->add('ipn', TextColumn::class, [
                'label' => $this->translator->trans('part.table.ipn'),
                'orderField' => 'NATSORT(part.ipn)'
            ])
            ->add('description', MarkdownColumn::class, [
                'label' => $this->translator->trans('part.table.description'),
            ])
            ->add('category', EntityColumn::class, [
                'label' => $this->translator->trans('part.table.category'),
                'property' => 'category',
                'orderField' => 'NATSORT(_category.name)'
            ])
            ->add('footprint', EntityColumn::class, [
                'property' => 'footprint',
                'label' => $this->translator->trans('part.table.footprint'),
                'orderField' => 'NATSORT(_footprint.name)'
            ])
            ->add('manufacturer', EntityColumn::class, [
                'property' => 'manufacturer',
                'label' => $this->translator->trans('part.table.manufacturer'),
                'orderField' => 'NATSORT(_manufacturer.name)'
            ])
            ->add('storelocation', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.storeLocations'),
                //We need to use a aggregate function to get the first store location, as we have a one-to-many relation
                'orderField' => 'NATSORT(MIN(_storelocations.name))',
                'data' => fn(Part $context) => $this->partDataTableHelper->renderStorageLocations($context),
            ], alias: 'storage_location')

            ->add('amount', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.amount'),
                'data' => fn(Part $context) => $this->partDataTableHelper->renderAmount($context),
                'orderField' => 'amountSum'
            ])
            ->add('reserved_amount', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.reserved_amount'),
                //Reserved amount is spread over the part lots' reservations, so it can not be sorted by in the database
                'orderable' => false,
                'data' => fn(Part $context) => $this->partDataTableHelper->renderReservedAmount($context),
            ])
            ->add('available_amount', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.available_amount'),
                'orderable' => false,
                'data' => fn(Part $context) => $this->partDataTableHelper->renderAvailableAmount($context),
            ])
            ->add('supplier_available_amount', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.supplier_available_amount'),
                //The stock is not stored in a way we could sort by (it is spread over the orderdetails), so this
                //column is purely informational
                'orderable' => false,
                'data' => fn(Part $context) => $this->partDataTableHelper->renderSupplierAvailableAmount($context),
            ])
            ->add('supplier', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.supplier'),
                //A part can have many suppliers, so we sort by the first one (see storelocation above). The leading
                //expression keeps the parts without any supplier at the end, regardless of the sort direction and
                //of how the DBMS orders NULLs (the direction is only appended to the last expression).
                'orderField' => 'CASE WHEN MIN(_suppliers.name) IS NULL THEN 1 ELSE 0 END, NATSORT(MIN(_suppliers.name))',
                'data' => fn(Part $context) => $this->partDataTableHelper->renderSuppliers($context),
            ])
            ->add('supplier_part_number', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.supplier_part_number'),
                //Same as for the supplier column. Empty supplier part numbers are treated like missing ones.
                'orderField' => 'CASE WHEN MIN(NULLIF(_orderdetails.supplierpartnr, \'\')) IS NULL THEN 1 ELSE 0 END, '
                    . 'NATSORT(MIN(NULLIF(_orderdetails.supplierpartnr, \'\')))',
                'data' => fn(Part $context) => $this->partDataTableHelper->renderSupplierPartNumbers($context),
            ])
            ->add('minamount', TextColumn::class, [
                'label' => $this->translator->trans('part.table.minamount'),
                'data' => fn(Part $context, $value): string => $this->amountFormatter->format(
                    $value,
                    $context->getPartUnit()
                ),
            ])
            ->add('partUnit', TextColumn::class, [
                'label' => $this->translator->trans('part.table.partUnit'),
                'orderField' => 'NATSORT(_partUnit.name)',
                'data' => function (Part $context): string {
                    $partUnit = $context->getPartUnit();
                    if ($partUnit === null) {
                        return '';
                    }

                    $tmp = $partUnit->getName();

                    if ($partUnit->getUnit()) {
                        $tmp .= ' (' . $partUnit->getUnit() . ')';
                    }
                    return $tmp;
                }
            ])
            ->add('partCustomState', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.partCustomState'),
                'orderField' => 'NATSORT(_partCustomState.name)',
                'data' => fn(Part $context): string
                    => $this->partDataTableHelper->renderPartCustomState($context->getPartCustomState()),
            ])
            ->add('addedDate', LocaleDateTimeColumn::class, [
                'label' => $this->translator->trans('part.table.addedDate'),
            ])
            ->add('lastModified', LocaleDateTimeColumn::class, [
                'label' => $this->translator->trans('part.table.lastModified'),
            ])
            ->add('needs_review', PrettyBoolColumn::class, [
                'label' => $this->translator->trans('part.table.needsReview'),
            ])
            ->add('favorite', PrettyBoolColumn::class, [
                'label' => $this->translator->trans('part.table.favorite'),
            ])
            ->add('manufacturing_status', EnumColumn::class, [
                'label' => $this->translator->trans('part.table.manufacturingStatus'),
                'class' => ManufacturingStatus::class,
                'render' => function (?ManufacturingStatus $status, Part $context): string {
                    if ($status === null) {
                        return '';
                    }

                    return $this->translator->trans($status->toTranslationKey());
                },
            ])
            ->add('manufacturer_product_number', TextColumn::class, [
                'label' => $this->translator->trans('part.table.mpn'),
                'orderField' => 'NATSORT(part.manufacturer_product_number)'
            ])
            ->add('mass', SIUnitNumberColumn::class, [
                'label' => $this->translator->trans('part.table.mass'),
                'unit' => 'g'
            ])
            ->add('gtin', TextColumn::class, [
                'label' => $this->translator->trans('part.table.gtin'),
                'orderField' => 'NATSORT(part.gtin)'
            ])
            ->add('tags', TagsColumn::class, [
                'label' => $this->translator->trans('part.table.tags'),
                'data' => static fn(Part $context) => $context->getSortedTagEntities(),
                //Sorted by the first tag name in a subquery: joining the tags would repeat the rows counted by other
                //filters (like the number of lots), and change their results.
                //The first tag is the one without a naturally smaller tag, like the first badge shown (MIN() would
                //compare the names binary instead, e.g. "a10" before "a2"). MIN() only picks one of naturally equal names.
                'orderField' => 'CASE WHEN EXISTS (SELECT _tagSort1 FROM '.Tag::class.' _tagSort1 WHERE _tagSort1 MEMBER OF part.tagEntities) THEN 0 ELSE 1 END, '
                    .'NATSORT((SELECT MIN(_tagSort2.name) FROM '.Tag::class.' _tagSort2 WHERE _tagSort2 MEMBER OF part.tagEntities '
                    .'AND NOT EXISTS (SELECT _tagSort3 FROM '.Tag::class.' _tagSort3 WHERE _tagSort3 MEMBER OF part.tagEntities '
                    .'AND NATSORT(_tagSort3.name) < NATSORT(_tagSort2.name))))',
            ])
            ->add('attachments', PartAttachmentsColumn::class, [
                'label' => $this->translator->trans('part.table.attachments'),
                'orderable' => false,
            ])
            ->add('eda_reference', TextColumn::class, [
                'label' => $this->translator->trans('part.table.eda_reference'),
                'data' => static fn(Part $context) => $context->getEdaInfo()->getReferencePrefix() ?? '',
                'orderField' => 'NATSORT(part.eda_info.reference_prefix)'
            ])
            ->add('eda_value', TextColumn::class, [
                'label' => $this->translator->trans('part.table.eda_value'),
                'data' => static fn(Part $context) => $context->getEdaInfo()->getValue() ?? '',
                'orderField' => 'NATSORT(part.eda_info.value)'
            ])
            ->add('eda_status', HTMLColumn::class, [
                'label' => $this->translator->trans('part.table.eda_status'),
                'data' => fn(Part $context) => $this->partDataTableHelper->renderEdaStatus($context),
                'className' => 'text-center',
                'orderable' => false,
            ]);

        //Add a column to list the projects where the part is used, when the user has the permission to see the projects
        if ($this->security->isGranted('read', Project::class)) {
            $this->csh->add('projects', HTMLColumn::class, [
                'label' => $this->translator->trans('project.labelp'),
                'orderable' => false,
                'data' => function (Part $context): string {
                    //Only show the first 5 projects names
                    $projects = $context->getProjects();
                    $tmp = "";

                    $max = 5;

                    for ($i = 0; $i < min($max, count($projects)); $i++) {
                        $url = $this->urlGenerator->infoURL($projects[$i]);
                        $tmp .= sprintf('<a href="%s">%s</a>', $url, htmlspecialchars($projects[$i]->getName()));
                        if ($i < count($projects) - 1) {
                            $tmp .= ", ";
                        }
                    }

                    if (count($projects) > $max) {
                        $tmp .= ", + " . (count($projects) - $max);
                    }

                    return $tmp;
                },
            ]);
        }

        $this->csh
            //New columns are added at the end, as the browsers save the ordering by the column index
            ->add('supplySecuredUntil', LocaleDateTimeColumn::class, [
                'label' => $this->translator->trans('supply_secured.until'),
                'timeFormat' => 'none',
                'timezone' => 'UTC',
            ])
            ->add('manufacturerLeadTime', HTMLColumn::class, [
                'label' => $this->translator->trans('part.manufacturer_lead_time'),
                'orderField' => self::MANUFACTURER_LEAD_TIME_ORDER_DQL,
                'data' => fn(Part $context) => $this->partDataTableHelper->renderManufacturerLeadTime($context),
            ])
            ->add('edit', IconLinkColumn::class, [
                'label' => $this->translator->trans('part.table.edit'),
                'orderable' => false,
                'href' => fn($value, Part $context) => $this->urlGenerator->editURL($context),
                'disabled' => fn($value, Part $context) => !$this->security->isGranted('edit', $context),
                'title' => $this->translator->trans('part.table.edit.title'),
            ]);

        //Apply the user configured order and visibility and add the columns to the table
        $this->csh->applyVisibilityAndConfigureColumns($dataTable, $this->tableSettings->partsDefaultColumns,
            "TABLE_PARTS_DEFAULT_COLUMNS");

        [$order_column, $order_direction] = $options['order'] ?? ['name', DataTable::SORT_ASCENDING];
        //The order may come from a stored custom view, whose column was removed or can not be sorted by anymore
        if (!isset(self::getSortableColumns($dataTable)[$order_column])) {
            [$order_column, $order_direction] = ['name', DataTable::SORT_ASCENDING];
        }

        $dataTable->addOrderBy($order_column, $order_direction)
            ->createAdapter(TwoStepORMAdapter::class, [
                'filter_query' => $this->getFilterQuery(...),
                'detail_query' => $this->getDetailQuery(...),
                'post_detail_query' => $this->fetchCollections(...),
                'entity' => Part::class,
                'hydrate' => AbstractQuery::HYDRATE_OBJECT,
                //Use the simple total query, as we just want to get the total number of parts without any conditions
                //For this the normal query would be pretty slow
                'simple_total_query' => true,
                'criteria' => [
                    function (QueryBuilder $builder) use ($options): void {
                        $this->buildCriteria($builder, $options);
                    },
                    new SearchCriteriaProvider(),
                ],
                'query_modifier' => $this->addJoins(...),
            ]);
    }

    /**
     * Returns the columns of the given parts table, by which it can be sorted, as an array of their names to their labels.
     * @return array<string, string>
     */
    public static function getSortableColumns(DataTable $dataTable): array
    {
        $columns = [];
        foreach ($dataTable->getColumns() as $column) {
            if ($column->isOrderable()) {
                $label = trim(strip_tags($column->getLabel()));
                $columns[$column->getName()] = $label !== '' ? $label : $column->getName();
            }
        }

        return $columns;
    }


    private function getFilterQuery(QueryBuilder $builder): void
    {
        /* In the filter query we only select the IDs. The fetching of the full entities is done in the detail query.
         * We only need to join the entities here, so we can filter by them.
         * The filter conditions are added to this QB in the buildCriteria method.
         *
         * The amountSum field and the joins are dynmically added by the addJoins method, if the fields are used in the query.
         * This improves the performance, as we do not need to join all tables, if we do not need them.
         */
        $builder
            ->select('part.id')
            ->addSelect('part.minamount AS HIDDEN minamount')
            ->from(Part::class, 'part')

            //The other group by fields, are dynamically added by the addJoins method
            ->addGroupBy('part');
    }

    private function getDetailQuery(QueryBuilder $builder, array $filter_results): void
    {
        $ids = array_map(static fn($row) => $row['id'], $filter_results);

        /*
         * In this query we take the IDs which were filtered, paginated and sorted in the filter query, and fetch the
         * full entities.
         * We fetch join the to-one associations here and a single collection (the part lots), as these do not cause
         * a cartesian product of result rows.
         * The other to-many associations (collections) are loaded afterward in separate queries by fetchCollections().
         * The only condition should be for the IDs.
         * It is important that elements are ordered the same way, as the IDs are passed, or ordering will be wrong.
         *
         * We do not require the subqueries like amountSum here, as it is not used to render the table (and only for sorting)
         */
        $builder
            ->select('part')
            ->addSelect('category')
            ->addSelect('footprint')
            ->addSelect('manufacturer')
            ->addSelect('partUnit')
            ->addSelect('partCustomState')
            ->addSelect('master_picture_attachment')
            ->addSelect('footprint_attachment')
            ->addSelect('built_project')
            ->addSelect('partLots')
            ->addSelect('storelocations')
            ->from(Part::class, 'part')

            //Do not join any other to-many associations here: Every additional to-many join multiplies the number of
            //result rows, which all have to be hydrated by doctrine, even if they contain no new data.
            //Also do not group by anything: Grouping by an entity groups by all of its columns, which is expensive
            //and with fetch-joined collections would cut off their elements (issue #190).

            ->leftJoin('part.category', 'category')
            ->leftJoin('part.master_picture_attachment', 'master_picture_attachment')
            ->leftJoin('part.footprint', 'footprint')
            ->leftJoin('footprint.master_picture_attachment', 'footprint_attachment')
            ->leftJoin('part.manufacturer', 'manufacturer')
            ->leftJoin('part.partUnit', 'partUnit')
            ->leftJoin('part.partCustomState', 'partCustomState')
            ->leftJoin('part.built_project', 'built_project')
            ->leftJoin('part.partLots', 'partLots')
            ->leftJoin('partLots.storage_location', 'storelocations')
            ->where('part.id IN (:ids)')
            ->setParameter('ids', $ids)

            ->setHint(Query::HINT_READ_ONLY, true)
            ->setHint(Query::HINT_FORCE_PARTIAL_LOAD, false)
        ;

        //Get the results in the same order as the IDs were passed
        FieldHelper::addOrderByFieldParam($builder, 'part.id', 'ids');
    }

    /**
     * Loads the remaining collections of the parts fetched by the detail query, with one query per collection.
     * As the parts are already managed by the entity manager, doctrine hydrates the fetch joined collections into the
     * existing part objects and marks them as initialized, so no lazy loading is needed later while rendering.
     * This is much cheaper than fetch joining all collections in the detail query, where the number of result rows
     * would be the product of the collection sizes.
     * @param  Part[]  $parts
     */
    private function fetchCollections(EntityManagerInterface $em, array $parts): void
    {
        //The collections to load, with the to-one associations of their elements, which should be fetched too
        $collections = [
            'orderdetails' => ['orderdetails.supplier'],
            'attachments' => [],
            //The parent is needed for the color, which a tag inherits
            'tagEntities' => ['tagEntities.parent'],
            //The build_part of a project is the inverse side of a one-to-one, which doctrine would otherwise load with
            //an extra query for every project
            'project_bom_entries' => ['project_bom_entries.project', '_sub0.build_part'],
        ];

        foreach ($collections as $collection => $subJoins) {
            $qb = $em->createQueryBuilder()
                ->select('PARTIAL part.{id}', $collection)
                ->from(Part::class, 'part')
                ->leftJoin('part.'.$collection, $collection)
                ->where('part IN (:parts)')
                ->setParameter('parts', $parts);

            foreach ($subJoins as $i => $subJoin) {
                $qb->addSelect('_sub'.$i)->leftJoin($subJoin, '_sub'.$i);
            }

            $qb->getQuery()
                ->setHint(Query::HINT_READ_ONLY, true)
                ->getResult();
        }
    }

    /**
     * Adds the lead time (in days) used by MANUFACTURER_LEAD_TIME_ORDER_DQL to the given query, if it is sorted by it.
     */
    public static function addManufacturerLeadTimeOrder(QueryBuilder $builder): QueryBuilder
    {
        if (str_contains($builder->getDQL(), 'manufacturerLeadTimeOrder')) {
            $builder->addSelect(
                '(
                    SELECT AVG(CASE WHEN _leadTimePart.manufacturerLeadTimeWeeks IS NOT NULL
                        THEN _leadTimePart.manufacturerLeadTimeWeeks * 7 ELSE _leadTime2.lead_time_days END)
                    FROM ' . Part::class . ' _leadTimePart
                    LEFT JOIN _leadTimePart.orderdetails _leadTime2 WITH _leadTime2.obsolete = false
                    WHERE _leadTimePart.id = part.id
                ) AS HIDDEN manufacturerLeadTimeOrder'
            );
        }

        return $builder;
    }

    /**
     * This function is called right before the filter query is executed.
     * We use it to dynamically add joins to the query, if the fields are used in the query.
     * @param  QueryBuilder  $builder
     * @return QueryBuilder
     */
    private function addJoins(QueryBuilder $builder): QueryBuilder
    {
        //Check if the query contains certain conditions, for which we need to add additional joins
        //The join fields get prefixed with an underscore, so we can check if they are used in the query easy without confusing them for a part subfield
        $dql = $builder->getDQL();

        self::addManufacturerLeadTimeOrder($builder);

        //Add the amountSum field, if it is used in the query
        if (str_contains($dql, 'amountSum')) {
            //Calculate amount sum using a subquery, so we can filter and sort by it
            $builder->addSelect(
                '(
                    SELECT COALESCE(SUM(partLot.amount), 0.0)
                    FROM ' . PartLot::class . ' partLot
                    WHERE partLot.part = part.id
                    AND partLot.instock_unknown = false
                    AND (partLot.expiration_date IS NULL OR partLot.expiration_date > CURRENT_DATE())
                ) AS HIDDEN amountSum'
            );
        }

        if (str_contains($dql, '_category')) {
            $builder->leftJoin('part.category', '_category');
            $builder->addGroupBy('_category');
        }
        if (str_contains($dql, '_master_picture_attachment')) {
            $builder->leftJoin('part.master_picture_attachment', '_master_picture_attachment');
            $builder->addGroupBy('_master_picture_attachment');
        }
        if (str_contains($dql, '_partLots') || str_contains($dql, '_storelocations')) {
            $builder->leftJoin('part.partLots', '_partLots');
            $builder->leftJoin('_partLots.storage_location', '_storelocations');
            //Do not group by many-to-* relations, as it would restrict the COUNT having clauses to be maximum 1
            //$builder->addGroupBy('_partLots');
            //$builder->addGroupBy('_storelocations');
        }
        if (str_contains($dql, '_footprint')) {
            $builder->leftJoin('part.footprint', '_footprint');
            $builder->addGroupBy('_footprint');
        }
        if (str_contains($dql, '_manufacturer')) {
            $builder->leftJoin('part.manufacturer', '_manufacturer');
            $builder->addGroupBy('_manufacturer');
        }
        if (str_contains($dql, '_orderdetails') || str_contains($dql, '_suppliers')) {
            $builder->leftJoin('part.orderdetails', '_orderdetails');
            $builder->leftJoin('_orderdetails.supplier', '_suppliers');
            //Do not group by many-to-* relations, as it would restrict the COUNT having clauses to be maximum 1
            //$builder->addGroupBy('_orderdetails');
            //$builder->addGroupBy('_suppliers');
        }
        if (str_contains($dql, '_attachments')) {
            $builder->leftJoin('part.attachments', '_attachments');
            //Do not group by many-to-* relations, as it would restrict the COUNT having clauses to be maximum 1
            //$builder->addGroupBy('_attachments');
        }
        if (str_contains($dql, '_partUnit')) {
            $builder->leftJoin('part.partUnit', '_partUnit');
            $builder->addGroupBy('_partUnit');
        }
        if (str_contains($dql, '_partCustomState')) {
            $builder->leftJoin('part.partCustomState', '_partCustomState');
            $builder->addGroupBy('_partCustomState');
        }
        if (str_contains($dql, '_parameters')) {
            $builder->leftJoin('part.parameters', '_parameters');
            //Do not group by many-to-* relations, as it would restrict the COUNT having clauses to be maximum 1
            //$builder->addGroupBy('_parameters');
        }
        if (str_contains($dql, '_projectBomEntries')) {
            $builder->leftJoin('part.project_bom_entries', '_projectBomEntries');
            //Do not group by many-to-* relations, as it would restrict the COUNT having clauses to be maximum 1
            //$builder->addGroupBy('_projectBomEntries');
        }
        if (str_contains($dql, '_jobPart')) {
            $builder->leftJoin('part.bulkImportJobParts', '_jobPart');
            $builder->leftJoin('_jobPart.job', '_bulkImportJob');
            //Do not group by many-to-* relations, as it would restrict the COUNT having clauses to be maximum 1
            //$builder->addGroupBy('_jobPart');
            //$builder->addGroupBy('_bulkImportJob');
        }

        //When sorting by SI value, add NATSORT as a secondary sort so that parts without
        //an SI-prefixed value fall back to natural string ordering seamlessly.
        $orderByParts = $builder->getDQLPart('orderBy');
        foreach ($orderByParts as $orderBy) {
            foreach ($orderBy->getParts() as $part) {
                if (str_contains($part, 'SI_VALUE_SORT')) {
                    $direction = str_contains($part, 'DESC') ? 'DESC' : 'ASC';
                    $builder->addOrderBy('NATSORT(part.name)', $direction);
                    break 2;
                }
            }
        }

        return $builder;
    }

    private function buildCriteria(QueryBuilder $builder, array $options): void
    {
        //Apply the search criterias first
        if ($options['search'] instanceof PartSearchFilter) {
            $search = $options['search'];
            $search->apply($builder);
        }

        //We do the most stuff here in the filter class
        if ($options['filter'] instanceof PartFilter) {
            $filter = $options['filter'];
            $filter->apply($builder);
        }
    }
}
