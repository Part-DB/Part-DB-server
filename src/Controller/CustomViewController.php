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

namespace App\Controller;

use App\Controller\Helpers\SafeRedirectTrait;
use App\DataTables\Filters\PartFilter;
use App\Services\Parts\PartFilterRestorer;
use App\DataTables\PartsDataTable;
use App\Entity\UserSystem\CustomView;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\DataTable;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Saves the filters of the part lists as custom views, and lists, changes and deletes them.
 * The parts of a view are shown by PartListsController::showCustomView().
 */
#[Route(path: '/views')]
class CustomViewController extends AbstractController
{
    use SafeRedirectTrait;

    /**
     * @param  \Closure(): PartFilter  $partFilterFactory Creates a new PartFilter
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataTableFactory $dataTableFactory,
        #[AutowireServiceClosure(PartFilter::class)]
        private readonly \Closure $partFilterFactory,
        private readonly PartFilterRestorer $partFilterRestorer,
    ) {
    }

    #[Route(path: '', name: 'custom_view_list', methods: ['GET'])]
    public function list(): Response
    {
        $this->denyAccessUnlessGranted('@parts.read');

        $user = $this->getUser();
        $views = $this->entityManager->getRepository(CustomView::class)
            ->findVisibleFor($user instanceof User ? $user : null);

        return $this->render('parts/custom_views/list.html.twig', [
            'views' => $views,
        ]);
    }

    /**
     * Saves the filter of the part list, from which the form was sent, as a new view, or as the filter of an existing
     * view (if the ID of the view is given in "update"). The part list sends its filter in its normalized form.
     */
    #[Route(path: '/save', name: 'custom_view_save', methods: ['POST'])]
    public function save(Request $request, ValidatorInterface $validator): Response
    {
        $returnTo = $request->request->get('_redirect');

        $updateId = (string) $request->request->get('update', '');
        if ($updateId !== '') {
            $view = $this->entityManager->find(CustomView::class, (int) $updateId);
            if (!$view instanceof CustomView) {
                throw $this->createNotFoundException();
            }
            $this->denyAccessUnlessGranted('edit', $view);
        } else {
            $this->denyAccessUnlessGranted('create', CustomView::class);
            $user = $this->getUser();
            if (!$user instanceof User) {
                throw $this->createAccessDeniedException('Only logged-in users can save views!');
            }

            $view = (new CustomView())
                ->setOwner($user)
                ->setShared($request->request->getBoolean('shared') && $this->isGranted('share', CustomView::class));
            $view->setName(trim((string) $request->request->get('name', '')));
        }

        if (!$this->isCsrfTokenValid('custom_view_save', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'csfr_invalid');
            return $this->safeRedirect($returnTo, 'custom_view_list');
        }

        //Restore the filter, so that only valid constraints are stored
        $filter = ($this->partFilterFactory)();
        $data = json_decode((string) $request->request->get('filter', ''), true);
        try {
            $failed = is_array($data) ? $this->partFilterRestorer->restore($filter, $data) : ['*'];
        } catch (\InvalidArgumentException) {
            $failed = ['*'];
        }
        if ($failed !== []) {
            $this->addFlash('error', 'custom_view.save.invalid_filter');
            return $this->safeRedirect($returnTo, 'custom_view_list');
        }
        $view->setFilter($filter);

        if (!$this->applySort($view, (string) $request->request->get('sort_column', ''),
            (string) $request->request->get('sort_direction', DataTable::SORT_ASCENDING))) {
            $this->addFlash('error', 'custom_view.save.invalid_sort');
            return $this->safeRedirect($returnTo, 'custom_view_list');
        }

        if (count($validator->validate($view)) > 0) {
            $this->addFlash('error', 'custom_view.save.no_name');
            return $this->safeRedirect($returnTo, 'custom_view_list');
        }

        $this->entityManager->persist($view);
        $this->entityManager->flush();

        $this->addFlash('success', $updateId !== '' ? 'custom_view.update.success' : 'custom_view.save.success');

        return $this->redirectToRoute('part_list_custom_view', ['id' => $view->getID()]);
    }

    #[Route(path: '/{id}/edit', name: 'custom_view_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(CustomView $view, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit', $view);

        $form = $this->createEditForm($view);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            //The choices of the form only contain the sortable columns
            $this->applySort($view, (string) $form->get('sortColumn')->getData(), (string) $form->get('sortDirection')->getData());
            $this->entityManager->flush();
            $this->addFlash('success', 'custom_view.edit.success');

            return $this->redirectToRoute('custom_view_list');
        }

        return $this->render('parts/custom_views/edit.html.twig', [
            'view' => $view,
            'form' => $form,
        ]);
    }

    #[Route(path: '/{id}/delete', name: 'custom_view_delete', requirements: ['id' => '\d+'], methods: ['DELETE', 'POST'])]
    public function delete(CustomView $view, Request $request): Response
    {
        $this->denyAccessUnlessGranted('delete', $view);

        if (!$this->isCsrfTokenValid('delete_custom_view'.$view->getID(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'csfr_invalid');
            return $this->redirectToRoute('custom_view_list');
        }

        $this->entityManager->remove($view);
        $this->entityManager->flush();

        $this->addFlash('success', 'custom_view.delete.success');

        return $this->redirectToRoute('custom_view_list');
    }

    private function createEditForm(CustomView $view): FormInterface
    {
        $builder = $this->createFormBuilder($view)
            ->add('name', TextType::class, [
                'label' => 'custom_view.name',
            ]);

        if ($this->isGranted('share', $view)) {
            $builder->add('shared', CheckboxType::class, [
                'label' => 'custom_view.shared',
                'help' => 'custom_view.shared.help',
                'required' => false,
            ]);
        }

        return $builder
            ->add('sortColumn', ChoiceType::class, [
                'label' => 'custom_view.sort_column',
                'choices' => array_flip($this->getSortableColumns()),
                'choice_translation_domain' => false,
                'placeholder' => 'custom_view.sort_column.default',
                'required' => false,
                'mapped' => false,
                'data' => $view->getSortColumn(),
            ])
            ->add('sortDirection', ChoiceType::class, [
                'label' => 'custom_view.sort_direction',
                'choices' => [
                    'custom_view.sort_direction.asc' => DataTable::SORT_ASCENDING,
                    'custom_view.sort_direction.desc' => DataTable::SORT_DESCENDING,
                ],
                'mapped' => false,
                'data' => $view->getSortDirection() ?? DataTable::SORT_ASCENDING,
            ])
            ->add('submit', SubmitType::class, [
                'label' => 'save',
            ])
            ->getForm();
    }

    /**
     * Sets the sort order of the view, if the column is a sortable column of the parts table (or empty for the
     * default order). Returns false if the column or the direction is invalid.
     */
    private function applySort(CustomView $view, string $column, string $direction): bool
    {
        if ($column === '') {
            $view->setSort(null);
            return true;
        }

        if (!isset($this->getSortableColumns()[$column]) || !in_array($direction, CustomView::SORT_DIRECTIONS, true)) {
            return false;
        }

        $view->setSort($column, $direction);

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function getSortableColumns(): array
    {
        return PartsDataTable::getSortableColumns($this->dataTableFactory->createFromType(PartsDataTable::class));
    }
}
