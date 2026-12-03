<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Controller;

use App\DataTables\PlannedBuildsDataTable;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Form\ProjectSystem\BuildPlannedBuildType;
use App\Helpers\Projects\BuildPlannedBuildRequest;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\ProjectSystem\ProjectPlanningHelper;
use App\Settings\BehaviorSettings\TableSettings;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route(path: '/planned_build')]
class PlannedBuildController extends AbstractController
{
    /**
     * The columns of the parts list on the info page that can be sorted by.
     */
    private const SORTABLE_COLUMNS = ['name', 'storage', 'needed', 'reserved', 'amount'];

    public function __construct(
        private readonly DataTableFactory $dataTableFactory,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route(path: '', name: 'planned_build_index')]
    public function index(Request $request, TableSettings $tableSettings): Response
    {
        $this->denyAccessUnlessGranted('@planned_builds.read');

        $table = $this->dataTableFactory->createFromType(PlannedBuildsDataTable::class, [],
            ['pageLength' => $tableSettings->fullDefaultPageSize])
            ->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('planned_builds/index.html.twig', [
            'datatable' => $table,
        ]);
    }

    #[Route(path: '/missing_parts', name: 'planned_build_missing_parts', methods: ['GET'])]
    public function missingParts(Request $request, ProjectPlanningHelper $planningHelper): Response
    {
        $this->denyAccessUnlessGranted('@planned_builds.read');

        $selected_ids = array_values(array_filter(
            array_map('intval', $request->query->all('plan')),
            static fn (int $id): bool => $id > 0
        ));

        $all_planned_builds = $this->entityManager->getRepository(PlannedBuild::class)->findBy(
            ['status' => PlannedBuildStatus::PLANNED],
            ['name' => 'ASC']
        );

        //Lists, per planned build, every part it can currently not be built with: not enough stock is reserved for
        //it (e.g. because there was not enough when it was planned) and not enough additional stock is available
        //to make up for it, or a lot's stock was reduced below what is reserved on it since (e.g. by a stocktake).
        //Optionally filtered to a subset of planned builds.
        $shortages = [];
        foreach ($all_planned_builds as $plannedBuild) {
            if ($selected_ids !== [] && !in_array($plannedBuild->getID(), $selected_ids, true)) {
                continue;
            }

            $rows = [];

            //Uses the same allocation as building, so stock is not counted twice for BOM entries using the same part
            foreach ($planningHelper->getPlannedWithdrawals($plannedBuild) as $allocation) {
                $bomEntry = $allocation['bomEntry'];
                $shortfall = $allocation['remaining'];
                if ($shortfall <= 0) {
                    continue;
                }

                $rows[] = [
                    'part' => $bomEntry->getPart(),
                    'reason' => $plannedBuild->getReservedAmountForBOMEntry($bomEntry) < $plannedBuild->getRequiredAmountForBOMEntry($bomEntry)
                        ? 'planned_build.missing_parts.reason.partial_reservation'
                        : 'planned_build.missing_parts.reason.lot_overcommitted',
                    'shortfall' => $shortfall,
                ];
            }

            if ($rows !== []) {
                $shortages[] = [
                    'plannedBuild' => $plannedBuild,
                    'rows' => $rows,
                ];
            }
        }

        return $this->render('planned_builds/missing_parts.html.twig', [
            'shortages' => $shortages,
            'all_planned_builds' => $all_planned_builds,
            'selected_ids' => $selected_ids,
        ]);
    }

    #[Route(path: '/{id}', name: 'planned_build_info', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function info(PlannedBuild $plannedBuild, Request $request, ProjectPlanningHelper $planningHelper): Response
    {
        $this->denyAccessUnlessGranted('read', $plannedBuild);

        $sort = $request->query->getString('sort', 'name');
        if (!in_array($sort, self::SORTABLE_COLUMNS, true)) {
            $sort = 'name';
        }
        $direction = 'desc' === $request->query->getString('dir', 'asc') ? 'desc' : 'asc';

        $buildForm = null;
        $canBuild = false;
        $missingBomEntries = [];
        if (PlannedBuildStatus::PLANNED === $plannedBuild->getStatus()) {
            $missingBomEntries = $planningHelper->getMissingBomEntriesForPlan($plannedBuild);
            //The current user can only build it from lots they may withdraw from
            $canBuild = [] === $missingBomEntries && $planningHelper->isFullyReserved($plannedBuild,
                fn (PartLot $lot): bool => $this->isGranted('withdraw', $lot));

            $buildForm = $this->createForm(BuildPlannedBuildType::class, new BuildPlannedBuildRequest($plannedBuild));

            $cancelForm = $this->createFormBuilder()
                ->add('comment', TextareaType::class, [
                    'label' => 'planned_build.cancel.comment',
                    'required' => false,
                ])
                ->add('submit', SubmitType::class, [
                    'label' => 'planned_build.cancel.btn',
                ])
                ->getForm();
        }

        return $this->render('planned_builds/info.html.twig', [
            'planned_build' => $plannedBuild,
            'build_form' => $buildForm,
            'cancel_form' => $cancelForm ?? null,
            'can_build' => $canBuild,
            'missing_bom_entries' => $missingBomEntries,
            'rows' => $planningHelper->getPartRows($plannedBuild, $sort, 'asc' === $direction),
            'sort' => $sort,
            'dir' => $direction,
        ]);
    }

    #[Route(path: '/{id}/build', name: 'planned_build_build', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function build(PlannedBuild $plannedBuild, Request $request, ProjectPlanningHelper $planningHelper, EventCommentHelper $commentHelper): Response
    {
        $this->denyAccessUnlessGranted('edit', $plannedBuild);
        $this->denyAccessUnlessGranted('@parts_stock.withdraw');

        //E.g. if it was already built or cancelled in the meantime (stale page, double submit)
        if (PlannedBuildStatus::PLANNED !== $plannedBuild->getStatus()) {
            $this->addFlash('error', 'planned_build.flash.not_planned');

            return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
        }

        $buildRequest = new BuildPlannedBuildRequest($plannedBuild);
        $form = $this->createForm(BuildPlannedBuildType::class, $buildRequest);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', 'planned_build.build.flash.invalid_input');

            return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
        }

        //Stock is only taken from lots the user may withdraw from (lots can be owned by other users)
        $canUseLot = fn (PartLot $lot): bool => $this->isGranted('withdraw', $lot);

        //Everything happens in one transaction, with the plan and the stock locked: otherwise two concurrent requests
        //could build the same plan twice, or the stock could be withdrawn by someone else in the meantime. If the
        //build is refused, everything (including a newly created lot for the builds) is rolled back.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $planningHelper->lockForBuild($plannedBuild);

            //The plan might have been built or cancelled by another request while we were waiting for the lock
            if (PlannedBuildStatus::PLANNED !== $plannedBuild->getStatus()) {
                $connection->rollBack();
                $this->addFlash('error', 'planned_build.flash.not_planned');

                return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
            }

            //The global stock permissions are not enough, as the lots can be owned by other users
            $this->denyAccessUnlessBuildAllowed($plannedBuild, $buildRequest, $planningHelper, $canUseLot);

            //When the user asked to add the builds to the builds part, but did not select an existing lot,
            //create a new one for them - mirroring ProjectBuildType's "create new lot" behavior.
            $project = $plannedBuild->getProject();
            if ($buildRequest->getAddBuildsToBuildsPart() && !$buildRequest->getBuildsPartLot() instanceof PartLot
                && $project?->getBuildPart() instanceof Part) {
                $lot = new PartLot();
                $description = 'Build ' . date('Y-m-d H:i:s');
                if ('' !== $buildRequest->getComment()) {
                    $description .= ' (' . $buildRequest->getComment() . ')';
                }
                $lot->setDescription($description);
                $project->getBuildPart()->addPartLot($lot);
                $buildRequest->setBuildsPartLot($lot);
            }

            if ('' !== $buildRequest->getComment()) {
                $commentHelper->setMessage($buildRequest->getComment());
            }

            //Flush first, so that a newly created part lot gets a DB id before it is logged.
            $this->entityManager->flush();
            $planningHelper->doBuild($buildRequest, $canUseLot);
            $this->entityManager->flush();
            $connection->commit();

            $this->addFlash('success', 'planned_build.build.flash.success');
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($e instanceof AccessDeniedException || !$e instanceof \RuntimeException) {
                throw $e;
            }

            //Not enough usable stock: nothing was saved, so discard the unsaved changes too
            $this->entityManager->clear();
            $this->addFlash('error', 'planned_build.build.flash.not_fully_reserved');
        }

        return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
    }

    /**
     * Checks the permissions of the user for every stock operation building the given planned build will perform.
     */
    private function denyAccessUnlessBuildAllowed(PlannedBuild $plannedBuild, BuildPlannedBuildRequest $buildRequest, ProjectPlanningHelper $planningHelper, \Closure $canUseLot): void
    {
        //The allocation only uses lots the user may withdraw from, this is just a safety net
        foreach ($planningHelper->getPlannedWithdrawals($plannedBuild, $canUseLot) as $allocation) {
            foreach ($allocation['lots'] as $used) {
                $this->denyAccessUnlessGranted('withdraw', $used['lot']);
            }
        }

        if ($buildRequest->getAddBuildsToBuildsPart()) {
            $buildsPartLot = $buildRequest->getBuildsPartLot();
            if ($buildsPartLot instanceof PartLot) {
                $this->denyAccessUnlessGranted('add', $buildsPartLot);
            } else {
                //A new lot is created on the builds part, which requires the permission to edit that part
                $buildPart = $plannedBuild->getProject()?->getBuildPart();
                if (!$buildPart instanceof Part) {
                    throw $this->createAccessDeniedException('No part lot to add the builds to was given!');
                }
                $this->denyAccessUnlessGranted('edit', $buildPart);
            }
        }
    }

    #[Route(path: '/{id}/cancel', name: 'planned_build_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(PlannedBuild $plannedBuild, Request $request, ProjectPlanningHelper $planningHelper, EventCommentHelper $commentHelper): Response
    {
        $this->denyAccessUnlessGranted('edit', $plannedBuild);
        $this->denyAccessUnlessGranted('@parts_stock.release');

        //E.g. if it was already built or cancelled in the meantime (stale page, double submit)
        if (PlannedBuildStatus::PLANNED !== $plannedBuild->getStatus()) {
            $this->addFlash('error', 'planned_build.flash.not_planned');

            return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
        }

        if ($this->isCsrfTokenValid('cancel' . $plannedBuild->getID(), $request->request->get('_token'))) {
            $comment = $request->request->get('comment');
            if (is_string($comment) && '' !== $comment) {
                $commentHelper->setMessage($comment);
            }

            //The plan is locked while cancelling, so that it can not be built at the same time
            if ($planningHelper->cancelLocked($plannedBuild)) {
                $this->addFlash('success', 'planned_build.cancel.flash.success');
            } else {
                $this->addFlash('error', 'planned_build.flash.not_planned');
            }
        }

        return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
    }

    #[Route(path: '/{id}', name: 'planned_build_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(PlannedBuild $plannedBuild, Request $request, ProjectPlanningHelper $planningHelper): Response
    {
        $this->denyAccessUnlessGranted('delete', $plannedBuild);

        //Deleting an active plan releases its reservations, which requires the same permission as cancelling it
        if (PlannedBuildStatus::PLANNED === $plannedBuild->getStatus()) {
            $this->denyAccessUnlessGranted('@parts_stock.release');
        }

        if ($this->isCsrfTokenValid('delete_planned_build' . $plannedBuild->getID(), $request->request->get('_token'))) {
            //A still-planned plan is cancelled (releasing its reservations) before it is removed, so removing
            //a planned build from the history list can never leave orphaned reservations behind. The plan is locked
            //meanwhile, so that it can not be built at the same time.
            $planningHelper->deleteLocked($plannedBuild);
            $this->addFlash('success', 'planned_build.delete.flash.success');
        }

        return $this->redirectToRoute('planned_build_index');
    }
}
