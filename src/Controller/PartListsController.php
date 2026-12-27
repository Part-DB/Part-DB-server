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

namespace App\Controller;

use App\DataTables\ErrorDataTable;
use App\Controller\Helpers\SafeRedirectTrait;
use App\DataTables\Filters\PartFilter;
use App\DataTables\Filters\PartSearchFilter;
use App\DataTables\Filters\PartSearchSort;
use App\DataTables\PartsDataTable;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\Parts\Tag;
use App\Entity\ProjectSystem\Project;
use App\Entity\UserSystem\CustomView;
use App\Exceptions\InvalidRegexException;
use App\Form\Filters\PartFilterType;
use App\Services\Parts\PartFilterRestorer;
use App\Services\Parts\PartsTableActionHandler;
use App\Settings\BehaviorSettings\SidebarSettings;
use App\Settings\BehaviorSettings\TableSettings;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Symfony\Component\Translation\t;

class PartListsController extends AbstractController
{
    use SafeRedirectTrait;

    /**
     * @param  \Closure(): PartFilter  $partFilterFactory Creates a new PartFilter
     */
    public function __construct(private readonly EntityManagerInterface $entityManager,
        #[AutowireServiceClosure(PartFilter::class)]
        private readonly \Closure $partFilterFactory,
        private readonly DataTableFactory $dataTableFactory,
        private readonly TranslatorInterface $translator,
        private readonly TableSettings $tableSettings,
        private readonly SidebarSettings $sidebarSettings,
        private readonly PartFilterRestorer $partFilterRestorer,
    )
    {
    }

    /**
     * Gets the filter operator to use by default (INCLUDING_CHILDREN or =)
     * @return string
     */
    private function getFilterOperator(): string
    {
        return $this->sidebarSettings->dataStructureNodesTableIncludeChildren ? 'INCLUDING_CHILDREN' : '=';
    }

    #[Route(path: '/table/action', name: 'table_action', methods: ['POST'])]
    public function tableAction(Request $request, PartsTableActionHandler $actionHandler): Response
    {
        $this->denyAccessUnlessGranted('@parts.edit');

        $redirect = $request->request->get('redirect_back');
        $ids = $request->request->get('ids');
        $action = $request->request->get('action');
        $target = $request->request->get('target');
        $redirectResponse = null;

        if (!$this->isCsrfTokenValid('table_action', $request->request->get('_token'))) {
            $this->addFlash('error', 'csfr_invalid');

            return $this->safeRedirect($redirect, 'parts_show_all');
        }

        if (null === $action || null === $ids) {
            $this->addFlash('error', 'part.table.actions.no_params_given');
        } else {
            $errors = [];

            $parts = $actionHandler->idStringToArray($ids);
            $redirectResponse = $actionHandler->handleAction($action, $parts, $target ? (int) $target : null, $redirect, $errors);

            //Save changes
            $this->entityManager->flush();

            if (count($errors) === 0) {
                $this->addFlash('success', 'part.table.actions.success');
            } else {
                $this->addFlash('error', t('part.table.actions.error', ['%count%' => count($errors)]));
                //Create a flash message for each error
                foreach ($errors as $error) {
                    /** @var Part $part */
                    $part = $error['part'];

                    $this->addFlash('error',
                        t('part.table.actions.error_detail', [
                            '%part_name%' => $part->getName(),
                            '%part_id%' => $part->getID(),
                            '%message%' => $error['message']
                        ])
                    );
                }
            }
        }

        //If the action handler returned a response, we use it, otherwise we redirect back to the previous page.
        return $redirectResponse ?? $this->safeRedirect($redirect, 'parts_show_all');
    }

    /**
     * Disable the given form interface after creation of the form by removing and reattaching the form.
     */
    private function disableFormFieldAfterCreation(FormInterface $form, bool $disabled = true): void
    {
        $attrs = $form->getConfig()->getOptions();
        $attrs['disabled'] = $disabled;

        $parent = $form->getParent();
        if (!$parent instanceof FormInterface) {
            throw new \RuntimeException('This function can only be used on form fields that are children of another form!');
        }

        $parent->remove($form->getName());
        $parent->add($form->getName(), $form->getConfig()->getType()->getInnerType()::class, $attrs);
    }

    /**
     * Common implementation for the part list pages.
     * @param  Request  $request The request to parse
     * @param  string  $template  The template that should be rendered
     * @param  callable|null  $filter_changer  A function that is called with the filter object as parameter. This function can be used to customize the filter
     * @param  callable|null  $form_changer  A function that is called with the form object as parameter. This function can be used to customize the form
     * @param  array  $additonal_template_vars  Any additional template variables that should be passed to the template
     * @param  array  $additional_table_vars Any additional variables that should be passed to the table creation
     * @param  bool  $saveable_as_view Whether the filter of the list can be saved as a custom view
     * @param  CustomView|null  $current_view The custom view, which is shown, if any. Its filter can be updated from the list.
     */
    protected function showListWithFilter(Request $request, string $template, ?callable $filter_changer = null, ?callable $form_changer = null, array $additonal_template_vars = [], array $additional_table_vars = [],
        bool $saveable_as_view = true, ?CustomView $current_view = null): Response
    {
        $this->denyAccessUnlessGranted('@parts.read');

        $formRequest = clone $request;
        $formRequest->setMethod('GET');
        $filter = ($this->partFilterFactory)();
        if($filter_changer !== null){
            $filter_changer($filter);
        }

        //If we are in a post request for the tables, we only have to apply the filter form if the submit query param was set
        //This saves us some time from creating this complicated term on simple list pages, where no special filter is applied
        $filterForm = null;
        if ($request->getMethod() !== 'POST' || $request->query->has('part_filter')) {
            $filterForm = $this->createForm(PartFilterType::class, $filter, ['method' => 'GET']);
            if ($form_changer !== null) {
                $form_changer($filterForm);
            }

            $filterForm->handleRequest($formRequest);
        }

        $table = $this->dataTableFactory->createFromType(PartsDataTable::class, array_merge(
            ['filter' => $filter], $additional_table_vars),
            ['pageLength' => $this->tableSettings->fullDefaultPageSize, 'lengthMenu' => PartsDataTable::LENGTH_MENU])
            ->handleRequest($request);

        if ($table->isCallback()) {
            try {
                try {
                    return $table->getResponse();
                } catch (DriverException $driverException) {
                    if ($driverException->getCode() === 1139) {
                        //Convert the driver exception to InvalidRegexException so it has the same hanlder as for SQLite
                        throw InvalidRegexException::fromDriverException($driverException);
                    } else {
                        throw $driverException;
                    }
                }
            } catch (InvalidRegexException $exception) {
                $errors = $this->translator->trans('part.table.invalid_regex').': '.$exception->getReason();
                return ErrorDataTable::errorTable($this->dataTableFactory, $request, $errors);
            }
        }

        return $this->render($template, array_merge([
            'datatable' => $table,
            'filterForm' => $filterForm?->createView(),
            'custom_view_save' => $saveable_as_view ? $this->getCustomViewSaveData($filter, $table, $current_view) : null,
        ], $additonal_template_vars));
    }

    /**
     * Returns the data for the form to save the filter of the list as a custom view, or null if the user can not save it.
     * @return array{filter: string, columns: array<string, string>, view: CustomView|null}|null
     */
    private function getCustomViewSaveData(PartFilter $filter, DataTable $table, ?CustomView $current_view): ?array
    {
        $canUpdate = $current_view instanceof CustomView && $this->isGranted('edit', $current_view);
        if (!$canUpdate && !$this->isGranted('create', CustomView::class)) {
            return null;
        }

        return [
            'filter' => json_encode($filter->toNormalized(), JSON_THROW_ON_ERROR),
            'columns' => PartsDataTable::getSortableColumns($table),
            'view' => $canUpdate ? $current_view : null,
        ];
    }

    #[Route(path: '/view/{id}/parts', name: 'part_list_custom_view')]
    public function showCustomView(CustomView $view, Request $request): Response
    {
        $this->denyAccessUnlessGranted('read', $view);

        //Only report the problems on the page itself, not on the requests of the table
        $report = $request->getMethod() !== 'POST';
        //The filter form replaces the filter of the view. It is not submitted, if the user cleared all filters, so the
        //filter of the view must not be applied then.
        $replaced = $request->query->getBoolean('replace_view_filter');

        return $this->showListWithFilter($request,
            'parts/lists/custom_view_list.html.twig',
            function (PartFilter $filter) use ($view, $report, $replaced) {
                if ($replaced) {
                    return;
                }

                try {
                    $failed = $this->partFilterRestorer->restore($filter, $view->getFilter());
                } catch (\InvalidArgumentException) {
                    $failed = ['*'];
                }

                if ($report && $failed !== []) {
                    $this->addFlash('warning', 'custom_view.open.incomplete');
                }
            },
            null,
            ['view' => $view],
            ['order' => $view->getTableOrder()],
            current_view: $view
        );
    }

    #[Route(path: '/category/{id}/parts', name: 'part_list_category')]
    public function showCategory(Category $category, Request $request): Response
    {
        $this->denyAccessUnlessGranted('@categories.read');

        return $this->showListWithFilter($request,
            'parts/lists/category_list.html.twig',
            function (PartFilter $filter) use ($category) {
                $filter->category->setOperator($this->getFilterOperator())->setValue($category);
            }, function (FormInterface $filterForm) {
                $this->disableFormFieldAfterCreation($filterForm->get('category')->get('value'));
            }, [
                'entity' => $category,
                'repo' => $this->entityManager->getRepository(Category::class),
            ]
        );
    }

    #[Route(path: '/footprint/{id}/parts', name: 'part_list_footprint')]
    public function showFootprint(Footprint $footprint, Request $request): Response
    {
        $this->denyAccessUnlessGranted('@footprints.read');

        return $this->showListWithFilter($request,
            'parts/lists/footprint_list.html.twig',
            function (PartFilter $filter) use ($footprint) {
                $filter->footprint->setOperator($this->getFilterOperator())->setValue($footprint);
            }, function (FormInterface $filterForm) {
                $this->disableFormFieldAfterCreation($filterForm->get('footprint')->get('value'));
            }, [
                'entity' => $footprint,
                'repo' => $this->entityManager->getRepository(Footprint::class),
            ]
        );
    }

    #[Route(path: '/manufacturer/{id}/parts', name: 'part_list_manufacturer')]
    public function showManufacturer(Manufacturer $manufacturer, Request $request): Response
    {
        $this->denyAccessUnlessGranted('@manufacturers.read');

        return $this->showListWithFilter($request,
            'parts/lists/manufacturer_list.html.twig',
            function (PartFilter $filter) use ($manufacturer) {
                $filter->manufacturer->setOperator($this->getFilterOperator())->setValue($manufacturer);
            }, function (FormInterface $filterForm) {
                $this->disableFormFieldAfterCreation($filterForm->get('manufacturer')->get('value'));
            }, [
                'entity' => $manufacturer,
                'repo' => $this->entityManager->getRepository(Manufacturer::class),
            ]
        );
    }

    #[Route(path: '/store_location/{id}/parts', name: 'part_list_store_location')]
    public function showStorelocation(StorageLocation $storelocation, Request $request): Response
    {
        $this->denyAccessUnlessGranted('@storelocations.read');

        return $this->showListWithFilter($request,
            'parts/lists/store_location_list.html.twig',
            function (PartFilter $filter) use ($storelocation) {
                $filter->storelocation->setOperator($this->getFilterOperator())->setValue($storelocation);
            }, function (FormInterface $filterForm) {
                $this->disableFormFieldAfterCreation($filterForm->get('storelocation')->get('value'));
            }, [
                'entity' => $storelocation,
                'repo' => $this->entityManager->getRepository(StorageLocation::class),
            ]
        );
    }

    #[Route(path: '/supplier/{id}/parts', name: 'part_list_supplier')]
    public function showSupplier(Supplier $supplier, Request $request): Response
    {
        $this->denyAccessUnlessGranted('@suppliers.read');

        return $this->showListWithFilter($request,
            'parts/lists/supplier_list.html.twig',
            function (PartFilter $filter) use ($supplier) {
                $filter->supplier->setOperator($this->getFilterOperator())->setValue($supplier);
            }, function (FormInterface $filterForm) {
                $this->disableFormFieldAfterCreation($filterForm->get('supplier')->get('value'));
            }, [
                'entity' => $supplier,
                'repo' => $this->entityManager->getRepository(Supplier::class),
            ]
        );
    }

    #[Route(path: '/parts/by_tag/{tag}', name: 'part_list_tags', requirements: ['tag' => '.*'])]
    public function showTag(string $tag, Request $request): Response
    {
        $tag = trim($tag);

        return $this->showTagList($tag, $this->entityManager->getRepository(Tag::class)->findOneByName($tag), $request);
    }

    #[Route(path: '/tag/{id}/parts', name: 'part_list_tag', requirements: ['id' => '\d+'])]
    public function showTagById(Tag $tag, Request $request): Response
    {
        $this->denyAccessUnlessGranted('@tags.read');

        return $this->showTagList($tag->getName(), $tag, $request);
    }

    /**
     * Shows the parts with the tag of the given name. The tag entity is null, if no tag of that name exists.
     */
    private function showTagList(string $name, ?Tag $tagEntity, Request $request): Response
    {
        //Like for the other data structures, the parts of the tags below this tag are shown too, if configured
        $names = [$name];
        if ($tagEntity !== null && $this->sidebarSettings->dataStructureNodesTableIncludeChildren) {
            $names = $this->entityManager->getRepository(Tag::class)->getSubtreeNames($tagEntity);
        }

        return $this->showListWithFilter($request,
            'parts/lists/tags_list.html.twig',
            function (PartFilter $filter) use ($names) {
                $filter->tags->setOperator('ANY')->setValue(implode(Tag::SEPARATOR, $names));
            }, function (FormInterface $filterForm) {
                $this->disableFormFieldAfterCreation($filterForm->get('tags')->get('value'));
            }, [
                'tag' => $name,
                'entity' => $tagEntity,
            ]
        );
    }

    #[Route(path: '/parts/search', name: 'parts_search')]
    public function showSearch(Request $request, DataTableFactory $dataTable): Response
    {
        $searchFilter = PartSearchFilter::fromRequest($request);

        //If an ordering was chosen in the quick search, show the table sorted by the matching column (if there is one)
        $order = null;
        $order_column = PartSearchSort::fromRequest($request)?->getTableColumn();
        if ($order_column !== null) {
            $order = [$order_column, PartSearchSort::directionFromRequest($request) === \SortDirection::Descending ? DataTable::SORT_DESCENDING : DataTable::SORT_ASCENDING];
        }

        //Projects are not parts, but they can be found by their name and IPN, too.
        $projects = [];
        if (!$request->isMethod('POST') && $this->isGranted('@projects.read')) {
            $projects = $this->entityManager->getRepository(Project::class)
                ->findBySearchKeyword($searchFilter->getKeyword(), $searchFilter->isName(), $searchFilter->isIPN());
        }

        return $this->showListWithFilter($request,
            'parts/lists/search_list.html.twig',
            null,
            null,
            [
                'keyword' => $searchFilter->getKeyword(),
                'searchFilter' => $searchFilter,
                'projects' => $projects,
            ],
            [
                'search' => $searchFilter,
                'order' => $order,
            ],
            //The custom views do not contain the keyword of the search
            saveable_as_view: false
        );
    }

    #[Route(path: '/parts', name: 'parts_show_all')]
    public function showAll(Request $request): Response
    {
        return $this->showListWithFilter($request,'parts/lists/all_list.html.twig');
    }
}
