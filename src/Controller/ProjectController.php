<?php

declare(strict_types=1);

/*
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
namespace App\Controller;

use App\DataTables\ProjectBomEntriesDataTable;
use App\Controller\Helpers\SafeRedirectTrait;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Exceptions\PlanningStockConflictException;
use App\Exceptions\StockConflictException;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Form\ProjectSystem\BOMEntryEditType;
use App\Form\ProjectSystem\PlanProjectType;
use App\Form\ProjectSystem\ProjectAddPartsType;
use App\Form\ProjectSystem\ProjectBuildType;
use App\Helpers\Projects\PlanProjectRequest;
use App\Helpers\Projects\ProjectBuildRequest;
use App\Services\ImportExportSystem\BOMImporter;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\ProjectSystem\ProjectBuildHelper;
use App\Services\ProjectSystem\ProjectPlanningHelper;
use App\Settings\BehaviorSettings\TableSettings;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\SyntaxError;
use Omines\DataTablesBundle\DataTableFactory;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use App\Helpers\FilenameSanatizer;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Serializer\SerializerInterface;
use App\Services\ImportExportSystem\ProjectBomExporter;
use App\Services\LogSystem\EventCommentHelper;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;

use function Symfony\Component\Translation\t;

#[Route(path: '/project')]
class ProjectController extends AbstractController
{
    use SafeRedirectTrait;

    public function __construct(private readonly DataTableFactory $dataTableFactory)
    {
    }

    #[Route(path: '/{id}/info', name: 'project_info', requirements: ['id' => '\d+'])]
    public function info(Project $project, Request $request, ProjectBuildHelper $buildHelper, ProjectPlanningHelper $planningHelper, TableSettings $tableSettings): Response
    {
        $this->denyAccessUnlessGranted('read', $project);

        $table = $this->dataTableFactory->createFromType(ProjectBomEntriesDataTable::class, ['project' => $project],
            ['pageLength' => $tableSettings->fullDefaultPageSize])
            ->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        $number_of_builds = max(1, $request->query->getInt('n', 1));

        return $this->render('projects/info/info.html.twig', [
            'buildHelper' => $buildHelper,
            'planningHelper' => $planningHelper,
            'datatable' => $table,
            'project' => $project,
            'number_of_builds' => $number_of_builds,
        ]);
    }

    #[Route(path: '/{id}/bom/{bomEntry}/edit', name: 'project_bom_entry_edit', requirements: ['id' => '\d+', 'bomEntry' => '\d+'])]
    public function editBOMEntry(
        #[MapEntity(id: 'id')] Project $project,
        #[MapEntity(mapping: ['bomEntry' => 'id'])] ProjectBOMEntry $bomEntry,
        Request $request,
        EntityManagerInterface $entityManager,
        EventCommentHelper $commentHelper,
    ): Response {
        if ($bomEntry->getProject()?->getId() !== $project->getId()) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted('edit', $bomEntry);


        $form = $this->createForm(BOMEntryEditType::class, [
            'bom_entry' => $bomEntry,
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $commentHelper->setMessage($form->get('log_comment')->getData());
            $entityManager->flush();
            $this->addFlash('success', 'entity.edit_flash');

            return $this->redirectToRoute('project_info', ['id' => $project->getId()]);
        }

        if ($form->isSubmitted()) {
            $this->addFlash('error', 'entity.edit_flash.invalid');
        }

        return $this->render('projects/edit_bom_entry.html.twig', [
            'project' => $project,
            'bom_entry' => $bomEntry,
            'form' => $form,
        ]);
    }

    #[Route(path: '/{id}/bom/{bomEntry}', name: 'project_bom_entry_delete', requirements: ['id' => '\d+', 'bomEntry' => '\d+'], methods: ['DELETE'])]
    public function deleteBOMEntry(
        #[MapEntity(id: 'id')] Project $project,
        #[MapEntity(mapping: ['bomEntry' => 'id'])] ProjectBOMEntry $bomEntry,
        Request $request,
        EntityManagerInterface $entityManager,
        EventCommentHelper $commentHelper,
    ): Response {
        if ($bomEntry->getProject()?->getId() !== $project->getId()) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted('delete', $bomEntry);

        if ($this->isCsrfTokenValid('delete' . $bomEntry->getId(), $request->request->get('_token'))) {
            //A BOM entry that still has reservations for planned builds must not be deleted, as that would
            //silently break the "Total = Available + Reserved" invariant.
            if (!$bomEntry->getReservations()->isEmpty()) {
                $this->addFlash('error', 'project.bom_entry.delete.blocked_by_reservations');

                return $this->redirectToRoute('project_info', ['id' => $project->getId()]);
            }

            $commentHelper->setMessage($request->request->get('log_comment'));
            $entityManager->remove($bomEntry);
            $entityManager->flush();
            $this->addFlash('success', 'attachment_type.deleted');
        }

        return $this->redirectToRoute('project_info', ['id' => $project->getId()]);
    }

    #[Route(path: '/{id}/build', name: 'project_build', requirements: ['id' => '\d+'])]
    public function build(Project $project, Request $request, ProjectBuildHelper $buildHelper, EntityManagerInterface $entityManager, PartLotWithdrawAddHelper $withdrawAddHelper): Response
    {
        $this->denyAccessUnlessGranted('read', $project);

        //If no number of builds is given (or it is invalid), just assume 1
        $number_of_builds = $request->query->getInt('n', 1);
        if ($number_of_builds < 1) {
            $number_of_builds = 1;
        }

        $projectBuildRequest = new ProjectBuildRequest($project, $number_of_builds);
        $form = $this->createForm(ProjectBuildType::class, $projectBuildRequest);

        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                //Ensure that the user can withdraw stock from all parts
                $this->denyAccessUnlessGranted('@parts_stock.withdraw');
                //Ensure that the user is allowed to perform every single stock operation of this build
                $this->denyAccessUnlessBuildAllowed($projectBuildRequest);

                //Withdraw in a transaction with the used lots locked (and reloaded), so that stock that was reserved for a
                //planned build in the meantime can not be taken. The availability is checked again while withdrawing.
                $lots = [];
                foreach ($projectBuildRequest->getPartBomEntries() as $bomEntry) {
                    foreach ($projectBuildRequest->getPartLotsForBOMEntry($bomEntry) as $lot) {
                        if ($projectBuildRequest->getLotWithdrawAmount($lot) > 0) {
                            $lots[] = $lot;
                        }
                    }
                }
                //The lot the finished builds are added to is locked (and reloaded) too, so that concurrent builds can
                //not both add to the same old amount. A newly created lot (without ID) is skipped by lockLots().
                if ($projectBuildRequest->getAddBuildsToBuildsPart() && $projectBuildRequest->getBuildsPartLot() instanceof PartLot) {
                    $lots[] = $projectBuildRequest->getBuildsPartLot();
                }

                $connection = $entityManager->getConnection();
                $connection->beginTransaction();
                try {
                    $withdrawAddHelper->lockLots(...$lots);

                    $buildsPartLot = $projectBuildRequest->getBuildsPartLot();
                    if ($projectBuildRequest->getAddBuildsToBuildsPart() && $buildsPartLot instanceof PartLot && $buildsPartLot->getID() !== null) {
                        //The lot was reloaded by locking it, so it could have been moved to another part in the meantime
                        if ($buildsPartLot->getPart() !== $project->getBuildPart()) {
                            throw new StockConflictException('The builds part lot was moved to another part in the meantime!');
                        }
                        //Adding the builds would fail (e.g. its storage location is full), so tell the user before withdrawing anything
                        if (!$withdrawAddHelper->canAdd($buildsPartLot)) {
                            $connection->rollBack();
                            $entityManager->clear();
                            $this->addFlash('error', 'project.build.flash.builds_lot_not_addable');

                            return $this->redirectToRoute('project_build', ['id' => $project->getID(), 'n' => $number_of_builds]);
                        }
                    }

                    //We have to do a flush already here, so that the newly created partLot gets an ID and can be logged to DB later.
                    $entityManager->flush();
                    $buildHelper->doBuild($projectBuildRequest);
                    $entityManager->flush();
                    $connection->commit();
                } catch (StockConflictException) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }

                    //Not enough stock available anymore: nothing was saved, so discard the unsaved changes too
                    $entityManager->clear();
                    $this->addFlash('error', 'project.build.flash.stock_changed');

                    return $this->redirectToRoute('project_build', ['id' => $project->getID(), 'n' => $number_of_builds]);
                } catch (\Throwable $e) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }
                    throw $e;
                }

                $this->addFlash('success', 'project.build.flash.success');

                return $this->safeRedirect($request->get('_redirect'), 'project_info', ['id' => $project->getID()]);
            }

            $this->addFlash('error', 'project.build.flash.invalid_input');
        }

        return $this->render('projects/build/build.html.twig', [
            'buildHelper' => $buildHelper,
            'project' => $project,
            'build_request' => $projectBuildRequest,
            'number_of_builds' => $number_of_builds,
            'form' => $form,
        ]);
    }

    #[Route(path: '/{id}/plan', name: 'project_plan', requirements: ['id' => '\d+'])]
    public function plan(Project $project, Request $request, ProjectPlanningHelper $planningHelper): Response
    {
        $this->denyAccessUnlessGranted('read', $project);
        $this->denyAccessUnlessGranted('@planned_builds.create');
        //The planning page shows the parts and their stock (and the planned build pages require this permission too)
        $this->denyAccessUnlessGranted('@parts.read');

        //If no number of builds is given (or it is invalid), just assume 1
        $number_of_builds = $request->query->getInt('n', 1);
        if ($number_of_builds < 1) {
            $number_of_builds = 1;
        }
        //The number of builds is stored in a 32 bit integer column, so do not allow absurd values
        $number_of_builds = min($number_of_builds, PlanProjectRequest::MAX_NUMBER_OF_BUILDS);

        //Only lots the user may reserve from get a default amount: the fields of the other lots are disabled, so the
        //user could not clear them
        $planProjectRequest = new PlanProjectRequest($project, $number_of_builds,
            fn (PartLot $lot): bool => $this->isGranted('reserve', $lot));
        $form = $this->createForm(PlanProjectType::class, $planProjectRequest);

        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                //Ensure that the user can reserve stock for all parts
                $this->denyAccessUnlessGranted('@parts_stock.reserve');
                //The global permission is not enough, as part lots can be owned by other users. Disabled form
                //fields do not prevent a reservation either, as they keep their (prefilled) default values.
                $this->denyAccessUnlessPlanAllowed($planProjectRequest);

                try {
                    $plannedBuild = $planningHelper->createAndSavePlan($planProjectRequest);
                    $this->addFlash('success', 'planned_build.plan.flash.success');

                    return $this->redirectToRoute('planned_build_info', ['id' => $plannedBuild->getID()]);
                } catch (PlanningStockConflictException) {
                    //Somebody else reserved or withdrew the stock in the meantime
                    $this->addFlash('error', 'planned_build.plan.flash.stock_conflict');
                }
            } else {
                $this->addFlash('error', 'planned_build.plan.flash.invalid_input');
            }
        }

        return $this->render('projects/plan/plan.html.twig', [
            'planningHelper' => $planningHelper,
            'project' => $project,
            'plan_request' => $planProjectRequest,
            'number_of_builds' => $number_of_builds,
            'form' => $form,
        ]);
    }

    /**
     * Returns whether any BOM entry of the given project still has reservations for planned builds. Such entries
     * must not be removed (see deleteBOMEntry()), so the BOM can not be replaced as a whole either.
     */
    private function hasReservedBomEntries(Project $project): bool
    {
        foreach ($project->getBomEntries() as $bomEntry) {
            if (!$bomEntry->getReservations()->isEmpty()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks that the user may reserve stock from every lot the plan request will reserve from (lots can be owned
     * by other users, and disabled form fields keep their prefilled default values).
     */
    private function denyAccessUnlessPlanAllowed(PlanProjectRequest $planRequest): void
    {
        foreach ($planRequest->getPartGroups() as $group) {
            foreach ($planRequest->getPartLotsForPart($group['part']) as $lot) {
                if ($planRequest->getLotReservationAmount($lot) > 0) {
                    $this->denyAccessUnlessGranted('reserve', $lot);
                }
            }
        }
    }

    /**
     * Checks the permissions for every stock operation the build request will perform. The global @parts_stock
     * permissions are not enough, as part lots can be owned by other users. Disabled form fields do not prevent
     * the operations either, as they keep their (prefilled) default values.
     */
    private function denyAccessUnlessBuildAllowed(ProjectBuildRequest $buildRequest): void
    {
        foreach ($buildRequest->getPartBomEntries() as $bomEntry) {
            foreach ($buildRequest->getPartLotsForBOMEntry($bomEntry) as $lot) {
                if ($buildRequest->getLotWithdrawAmount($lot) > 0) {
                    $this->denyAccessUnlessGranted('withdraw', $lot);
                }
            }
        }

        if ($buildRequest->getAddBuildsToBuildsPart()) {
            $buildsPartLot = $buildRequest->getBuildsPartLot();
            if (!$buildsPartLot instanceof PartLot) {
                throw $this->createAccessDeniedException('No part lot to add the builds to was given!');
            }

            $this->denyAccessUnlessGranted('add', $buildsPartLot);

            //Creating a new lot on the builds part requires the permission to edit that part
            if ($buildsPartLot->getID() === null) {
                $this->denyAccessUnlessGranted('edit', $buildsPartLot->getPart());
            }
        }
    }

    #[Route(
        path: '/{id}/bom/export',
        name: 'project_bom_export',
        requirements: ['id' => '\d+'],
        methods: ['POST']
    )]
    public function exportBOM(
        Project $project,
        Request $request,
        ProjectBomExporter $projectBomExporter,
        SerializerInterface $serializer,
    ): Response {
        $this->denyAccessUnlessGranted('read', $project);

        /*
         * First run the normal BOM DataTable callback. This applies exactly the
         * same project restriction, search criteria and active column ordering
         * as the displayed table.
         *
         * We only use its hidden ID column. Rendered cell contents are discarded.
         */
        $table = $this->dataTableFactory->createFromType(
            ProjectBomEntriesDataTable::class,
            ['project' => $project],
        );

        $request->request->set('_dt', $table->getName());
        /*
         * Export every row matching the current search/filter.
         * Ignore the page currently displayed in the browser.
         */
        $request->request->set('start', 0);
        $request->request->set('length', -1);

        $table->handleRequest($request);

        if (!$table->isCallback()) {
            throw new \RuntimeException(
                'The BOM export request was not recognised as a DataTable callback.'
            );
        }

        $tableResponse = $table->getResponse();

        /** @var array{
         *     data?: list<array<string, mixed>>
         * } $payload
         */
        $payload = json_decode(
            $tableResponse->getContent() ?: '{}',
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        /*
         * The DataTable already contains a hidden ID column. Collect those IDs in
         * their returned order. That order is the currently selected table order.
         */
        $orderedIds = [];

        foreach ($payload['data'] ?? [] as $tableRow) {
            $id = filter_var(
                $tableRow['id'] ?? null,
                FILTER_VALIDATE_INT,
            );

            if ($id !== false) {
                $orderedIds[] = $id;
            }
        }

        $columns = array_values(
            array_filter(
                $request->request->all('exportColumns'),
                static fn(mixed $column): bool => is_string($column),
            )
        );

        $labels = array_values(
            array_filter(
                $request->request->all('exportLabels'),
                static fn(mixed $label): bool => is_string($label),
            )
        );

        if ($columns === []) {
            throw new \InvalidArgumentException(
                'No columns were specified for BOM export.'
            );
        }

        /*
         * Reload raw entities from Doctrine. The exporter verifies that every
         * entry belongs to this project and restores the DataTable's ID order.
         */
        $entries = $projectBomExporter->getOrderedEntries(
            $project,
            $orderedIds,
        );

        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = $projectBomExporter->createRow(
                $entry,
                $columns,
                $labels,
            );
        }

        $csv = $serializer->serialize($rows, 'csv', [
            'as_collection' => true,
            'csv_delimiter' => ';',
        ]);

        $filename = FilenameSanatizer::sanitizeFilename(
            sprintf(
                'project_%s_bom.csv',
                $project->getName(),
            )
        );

        $response = new Response($csv);

        $response->headers->set(
            'Content-Type',
            'text/csv; charset=UTF-8',
        );

        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                $filename,
                'project_bom.csv',
            )
        );

        return $response;
    }

    #[Route(path: '/{id}/import_bom', name: 'project_import_bom', requirements: ['id' => '\d+'])]
    public function importBOM(
        Request $request,
        EntityManagerInterface $entityManager,
        Project $project,
        BOMImporter $BOMImporter,
        ValidatorInterface $validator
    ): Response {
        $this->denyAccessUnlessGranted('edit', $project);

        $builder = $this->createFormBuilder();
        $builder->add('file', FileType::class, [
            'label' => 'import.file',
            'required' => true,
            'attr' => [
                'accept' => '.csv'
            ]
        ]);
        $builder->add('type', ChoiceType::class, [
            'label' => 'project.bom_import.type',
            'required' => true,
            'choices' => [
                'project.bom_import.type.kicad_pcbnew' => 'kicad_pcbnew',
                'project.bom_import.type.kicad_schematic' => 'kicad_schematic',
                'project.bom_import.type.generic_csv' => 'generic_csv',
            ]
        ]);
        $builder->add('clear_existing_bom', CheckboxType::class, [
            'label' => 'project.bom_import.clear_existing_bom',
            'required' => false,
            'data' => false,
            'help' => 'project.bom_import.clear_existing_bom.help',
        ]);
        $builder->add('submit', SubmitType::class, [
            'label' => 'import.btn',
        ]);

        $form = $builder->getForm();

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {

            //Clear existing BOM entries if requested
            if ($form->get('clear_existing_bom')->getData()) {
                if ($this->hasReservedBomEntries($project)) {
                    $this->addFlash('error', 'project.bom_import.clear_existing_bom.blocked_by_reservations');

                    return $this->redirectToRoute('project_import_bom', ['id' => $project->getID()]);
                }

                $project->getBomEntries()->clear();
                $entityManager->flush();
            }

            $import_type = $form->get('type')->getData();

            try {
                // For schematic imports, redirect to field mapping step
                if (in_array($import_type, ['kicad_schematic', 'generic_csv'], true)) {
                    // Store file content and options in session for field mapping step
                    $file_content = $form->get('file')->getData()->getContent();
                    $clear_existing = $form->get('clear_existing_bom')->getData();

                    $request->getSession()->set('bom_import_data', $file_content);
                    $request->getSession()->set('bom_import_clear', $clear_existing);

                    return $this->redirectToRoute('project_import_bom_map_fields', ['id' => $project->getID()]);
                }

                // For PCB imports, proceed directly
                $entries = $BOMImporter->importFileIntoProject($form->get('file')->getData(), $project, [
                    'type' => $import_type,
                ]);

                // Validate the project entries
                $errors = $validator->validateProperty($project, 'bom_entries', ['project_bom']);

                // If no validation errors occurred, save the changes and redirect to edit page
                if (count($errors) === 0) {
                    $this->addFlash('success', t('project.bom_import.flash.success', ['%count%' => count($entries)]));
                    $entityManager->flush();
                    return $this->redirectToRoute('project_edit', ['id' => $project->getID()]);
                }

                // When we get here, there were validation errors
                $this->addFlash('error', t('project.bom_import.flash.invalid_entries'));

            } catch (\UnexpectedValueException | SyntaxError $e) {
                $this->addFlash('error', t('project.bom_import.flash.invalid_file', ['%message%' => $e->getMessage()]));
            }
        }

        return $this->render('projects/import_bom.html.twig', [
            'project' => $project,
            'form' => $form,
            'errors' => $errors ?? null,
        ]);
    }

    #[Route(path: '/{id}/import_bom/map_fields', name: 'project_import_bom_map_fields', requirements: ['id' => '\d+'])]
    public function importBOMMapFields(
        Request $request,
        EntityManagerInterface $entityManager,
        Project $project,
        BOMImporter $BOMImporter,
        ValidatorInterface $validator,
        LoggerInterface $logger
    ): Response {
        $this->denyAccessUnlessGranted('edit', $project);

        // Get stored data from session
        $file_content = $request->getSession()->get('bom_import_data');
        $clear_existing = $request->getSession()->get('bom_import_clear', false);


        if (!$file_content) {
            $this->addFlash('error', 'project.bom_import.flash.session_expired');
            return $this->redirectToRoute('project_import_bom', ['id' => $project->getID()]);
        }

        // Detect fields and get suggestions
        $detected_delimiter = $BOMImporter->detectDelimiter($file_content);
        $detected_fields = $BOMImporter->detectFields($file_content, $detected_delimiter);
        $suggested_mapping = $BOMImporter->getSuggestedFieldMapping($detected_fields);

        // Create mapping of original field names to sanitized field names for template
        $field_name_mapping = [];
        foreach ($detected_fields as $field) {
            $sanitized_field = preg_replace('/[^a-zA-Z0-9_-]/', '_', $field);
            $field_name_mapping[$field] = $sanitized_field;
        }

        // Create form for field mapping
        $builder = $this->createFormBuilder();

        // Add delimiter selection
        $builder->add('delimiter', ChoiceType::class, [
            'label' => 'project.bom_import.delimiter',
            'required' => true,
            'data' => $detected_delimiter,
            'choices' => [
                'project.bom_import.delimiter.comma' => ',',
                'project.bom_import.delimiter.semicolon' => ';',
                'project.bom_import.delimiter.tab' => "\t",
            ]
        ]);

        // Get dynamic field mapping targets from BOMImporter
        $available_targets = $BOMImporter->getAvailableFieldTargets();
        $target_fields = ['project.bom_import.field_mapping.ignore' => ''];

        foreach ($available_targets as $target_key => $target_info) {
            $target_fields[$target_info['label']] = $target_key;
        }

        foreach ($detected_fields as $field) {
            // Sanitize field name for form use - replace invalid characters with underscores
            $sanitized_field = preg_replace('/[^a-zA-Z0-9_-]/', '_', $field);
            $builder->add('mapping_' . $sanitized_field, ChoiceType::class, [
                'label' => $field,
                'required' => false,
                'choices' => $target_fields,
                'data' => $suggested_mapping[$field] ?? '',
            ]);
        }

        $builder->add('submit', SubmitType::class, [
            'label' => 'project.bom_import.preview',
        ]);

        $form = $builder->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Build field mapping array with priority support
            $field_mapping = [];
            $field_priorities = [];
            $delimiter = $form->get('delimiter')->getData();

            foreach ($detected_fields as $field) {
                $sanitized_field = preg_replace('/[^a-zA-Z0-9_-]/', '_', $field);
                $target = $form->get('mapping_' . $sanitized_field)->getData();
                if (!empty($target)) {
                    $field_mapping[$field] = $target;

                    // Get priority from request (default to 10)
                    $priority = $request->request->get('priority_' . $sanitized_field, 10);
                    $field_priorities[$field] = (int) $priority;
                }
            }

            // Validate field mapping
            $validation = $BOMImporter->validateFieldMapping($field_mapping, $detected_fields);

            if (!$validation['is_valid']) {
                foreach ($validation['errors'] as $error) {
                    $this->addFlash('error', $error);
                }
                foreach ($validation['warnings'] as $warning) {
                    $this->addFlash('warning', $warning);
                }

                return $this->render('projects/import_bom_map_fields.html.twig', [
                    'project' => $project,
                    'form' => $form->createView(),
                    'detected_fields' => $detected_fields,
                    'suggested_mapping' => $suggested_mapping,
                    'field_name_mapping' => $field_name_mapping,
                ]);
            }

            // Show warnings but continue
            foreach ($validation['warnings'] as $warning) {
                $this->addFlash('warning', $warning);
            }

            try {
                // Re-detect fields with chosen delimiter
                $detected_fields = $BOMImporter->detectFields($file_content, $delimiter);

                // Clear existing BOM entries if requested
                if ($clear_existing) {
                    if ($this->hasReservedBomEntries($project)) {
                        $this->addFlash('error', 'project.bom_import.clear_existing_bom.blocked_by_reservations');

                        return $this->redirectToRoute('project_import_bom', ['id' => $project->getID()]);
                    }

                    $existing_count = $project->getBomEntries()->count();
                    $logger->info('Clearing existing BOM entries', [
                        'existing_count' => $existing_count,
                        'project_id' => $project->getID(),
                    ]);
                    $project->getBomEntries()->clear();
                    $entityManager->flush();
                    $logger->info('Existing BOM entries cleared');
                } else {
                    $existing_count = $project->getBomEntries()->count();
                    $logger->info('Keeping existing BOM entries', [
                        'existing_count' => $existing_count,
                        'project_id' => $project->getID(),
                    ]);
                }

                // Validate data before importing
                $validation_result = $BOMImporter->validateBOMData($file_content, [
                    'type' => 'kicad_schematic',
                    'field_mapping' => $field_mapping,
                    'field_priorities' => $field_priorities,
                    'delimiter' => $delimiter,
                ]);

                // Log validation results
                $logger->info('BOM import validation completed', [
                    'total_entries' => $validation_result['total_entries'],
                    'valid_entries' => $validation_result['valid_entries'],
                    'invalid_entries' => $validation_result['invalid_entries'],
                    'error_count' => count($validation_result['errors']),
                    'warning_count' => count($validation_result['warnings']),
                ]);

                // Show validation warnings to user
                foreach ($validation_result['warnings'] as $warning) {
                    $this->addFlash('warning', $warning);
                }

                // If there are validation errors, show them and stop
                 if (!empty($validation_result['errors'])) {
                    foreach ($validation_result['errors'] as $error) {
                        $this->addFlash('error', $error);
                    }

                    return $this->render('projects/import_bom_map_fields.html.twig', [
                        'project' => $project,
                        'form' => $form->createView(),
                        'detected_fields' => $detected_fields,
                        'suggested_mapping' => $suggested_mapping,
                        'field_name_mapping' => $field_name_mapping,
                        'validation_result' => $validation_result,
                    ]);
                }

                // Import with field mapping and priorities (validation already passed)
                $entries = $BOMImporter->stringToBOMEntries($file_content, [
                    'type' => 'kicad_schematic',
                    'field_mapping' => $field_mapping,
                    'field_priorities' => $field_priorities,
                    'delimiter' => $delimiter,
                ]);

                // Log entry details for debugging
                $logger->info('BOM entries created', [
                    'total_entries' => count($entries),
                ]);

                foreach ($entries as $index => $entry) {
                    $logger->debug("BOM entry {$index}", [
                        'name' => $entry->getName(),
                        'mountnames' => $entry->getMountnames(),
                        'quantity' => $entry->getQuantity(),
                        'comment' => $entry->getComment(),
                        'part_id' => $entry->getPart()?->getID(),
                    ]);
                }

                // Assign entries to project
                $logger->info('Adding BOM entries to project', [
                    'entries_count' => count($entries),
                    'project_id' => $project->getID(),
                ]);

                foreach ($entries as $index => $entry) {
                    $logger->debug("Adding BOM entry {$index} to project", [
                        'name' => $entry->getName(),
                        'part_id' => $entry->getPart()?->getID(),
                        'quantity' => $entry->getQuantity(),
                    ]);
                    $project->addBomEntry($entry);
                }

                // Validate the project entries (includes collection constraints)
                $errors = $validator->validateProperty($project, 'bom_entries', ['project_bom']);

                // If no validation errors occurred, save and redirect
                if (count($errors) === 0) {
                    $this->addFlash('success', t('project.bom_import.flash.success', ['%count%' => count($entries)]));
                    $entityManager->flush();

                    // Clear session data
                    $request->getSession()->remove('bom_import_data');
                    $request->getSession()->remove('bom_import_clear');

                    return $this->redirectToRoute('project_edit', ['id' => $project->getID()]);
                }

                // When we get here, there were validation errors
                $this->addFlash('error', t('project.bom_import.flash.invalid_entries'));

                //Print validation errors to log for debugging
                foreach ($errors as $error) {
                    $logger->error('BOM entry validation error', [
                        'message' => $error->getMessage(),
                        'invalid_value' => $error->getInvalidValue(),
                    ]);
                    //And show as flash message
                    $this->addFlash('error', $error->getMessage());
                }

            } catch (\UnexpectedValueException | SyntaxError $e) {
                $this->addFlash('error', t('project.bom_import.flash.invalid_file', ['%message%' => $e->getMessage()]));
            }
        }

        return $this->render('projects/import_bom_map_fields.html.twig', [
            'project' => $project,
            'form' => $form,
            'detected_fields' => $detected_fields,
            'suggested_mapping' => $suggested_mapping,
            'field_name_mapping' => $field_name_mapping,
        ]);
    }

    #[Route(path: '/add_parts', name: 'project_add_parts_no_id')]
    #[Route(path: '/{id}/add_parts', name: 'project_add_parts', requirements: ['id' => '\d+'])]
    public function addPart(Request $request, EntityManagerInterface $entityManager, ?Project $project): Response
    {
        if ($project instanceof Project) {
            $this->denyAccessUnlessGranted('edit', $project);
        } else {
            $this->denyAccessUnlessGranted('@projects.edit');
        }

        $form = $this->createForm(ProjectAddPartsType::class, null, [
            'project' => $project,
        ]);


        //Preset the BOM entries with the selected parts, when the form was not submitted yet
        $preset_data = new ArrayCollection();
        foreach (explode(',', (string) $request->get('parts', '')) as $part_id) {
            //Skip empty part IDs. Postgres seems to be especially sensitive to empty strings, as it does not allow them in integer columns
            if ($part_id === '') {
                continue;
            }

            $part = $entityManager->getRepository(Part::class)->find($part_id);
            if (null !== $part) {
                //If there is already a BOM entry for this part, we use this one (we edit it then)
                $bom_entry = $entityManager->getRepository(ProjectBOMEntry::class)->findOneBy([
                    'project' => $project,
                    'part' => $part
                ]);
                if ($bom_entry !== null) {
                    $preset_data->add($bom_entry);
                } else { //Otherwise create an empty one
                    $entry = new ProjectBOMEntry();
                    $entry->setProject($project);
                    $entry->setPart($part);
                    $preset_data->add($entry);
                }
            }
        }
        $form['bom_entries']->setData($preset_data);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $target_project = $project ?? $form->get('project')->getData();

            //Ensure that we really have acces to the selected project
            $this->denyAccessUnlessGranted('edit', $target_project);

            $data = $form->getData();
            $bom_entries = $data['bom_entries'];
            foreach ($bom_entries as $bom_entry) {
                $target_project->addBOMEntry($bom_entry);
            }


            $entityManager->flush();


            //If a (local) redirect query parameter is set, redirect to this page, otherwise just show the project info page
            return $this->safeRedirect($request->query->get('_redirect'), 'project_info', ['id' => $target_project->getID()]);
        }

        return $this->render('projects/add_parts.html.twig', [
            'project' => $project,
            'form' => $form,
        ]);
    }
}
