<?php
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

declare(strict_types=1);

namespace App\Controller;

use App\Services\InfoProviderSystem\ProviderErrorMessage;
use App\Entity\InfoProviderSystem\BulkImportJobStatus;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJob;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJobPart;
use App\Entity\Parts\Part;
use App\Entity\Parts\Supplier;
use App\Entity\UserSystem\User;
use App\Form\InfoProviderSystem\GlobalFieldMappingType;
use App\Services\EntityMergers\Mergers\PartMerger;
use App\Services\InfoProviderSystem\BulkInfoProviderService;
use App\Services\InfoProviderSystem\BulkRefreshResultsBuilder;
use App\Services\InfoProviderSystem\DTOs\BulkSearchFieldMappingDTO;
use App\Services\InfoProviderSystem\DTOs\BulkSearchPartResultsDTO;
use App\Services\InfoProviderSystem\DTOs\BulkSearchResponseDTO;
use App\Services\InfoProviderSystem\PartInfoRetriever;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMInvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/tools/bulk_info_provider_import')]
class BulkInfoProviderImportController extends AbstractController
{
    public function __construct(
        private readonly BulkInfoProviderService $bulkService,
        private readonly BulkRefreshResultsBuilder $refreshResultsBuilder,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'partdb.bulk_import.batch_size')]
        private readonly int $bulkImportBatchSize,
        #[Autowire(param: 'partdb.bulk_import.max_parts_per_operation')]
        private readonly int $bulkImportMaxParts
    ) {
    }

    /**
     * Convert field mappings from array format to FieldMappingDTO[].
     *
     * @param array $fieldMappings Array of field mapping arrays
     * @return BulkSearchFieldMappingDTO[] Array of FieldMappingDTO objects
     */
    private function convertFieldMappingsToDto(array $fieldMappings): array
    {
        $dtos = [];
        foreach ($fieldMappings as $mapping) {
            // Skip entries where field is null/empty (e.g. user added a row but didn't select a field)
            if (empty($mapping['field'])) {
                continue;
            }
            $dtos[] = new BulkSearchFieldMappingDTO(field: $mapping['field'], providers: $mapping['providers'], priority: $mapping['priority'] ?? 1);
        }
        return $dtos;
    }

    private function createErrorResponse(string $message, int $statusCode = 400, array $context = []): JsonResponse
    {
        $this->logger->warning('Bulk import operation failed', array_merge([
            'error' => $message,
            'user' => $this->getUser()?->getUserIdentifier(),
        ], $context));

        return $this->json([
            'success' => false,
            'error' => $message
        ], $statusCode);
    }

    /**
     * Persist the new entities, which the info provider system creates for a merged part (manufacturer, suppliers,
     * currencies and attachment types), as their relations do not cascade persist operations.
     * Footprints are not persisted here, as this might pollute the database with unwanted formatted footprints from the provider.
     */
    private function persistNewProviderEntities(Part $part): void
    {
        if ($part->getManufacturer() !== null) {
            $this->entityManager->persist($part->getManufacturer());
        }

        foreach ($part->getOrderdetails() as $orderdetail) {
            if ($orderdetail->getSupplier() !== null) {
                $this->entityManager->persist($orderdetail->getSupplier());
            }
            foreach ($orderdetail->getPricedetails() as $pricedetail) {
                if ($pricedetail->getCurrency() !== null) {
                    $this->entityManager->persist($pricedetail->getCurrency());
                }
            }
        }

        foreach ($part->getAttachments() as $attachment) {
            if ($attachment->getAttachmentType() !== null) {
                $this->entityManager->persist($attachment->getAttachmentType());
            }
        }
    }

    /**
     * Ensures that the current user is allowed to create all new entities, which applying the provider part would
     * add to the target part. This mirrors the allow_add option of the part edit form.
     * This must be called before merging, as otherwise the rejected part would stay modified in the unit of work
     * and would be written (or fail) on the next flush.
     * @throws \RuntimeException if the user is not allowed to create one of the new entities
     */
    private function denyUnlessNewProviderEntitiesAllowed(Part $target, Part $providerPart): void
    {
        //The merger keeps an already set manufacturer of the target part
        $entities = $target->getManufacturer() === null ? [$providerPart->getManufacturer()] : [];

        foreach ($providerPart->getOrderdetails() as $orderdetail) {
            $entities[] = $orderdetail->getSupplier();
            foreach ($orderdetail->getPricedetails() as $pricedetail) {
                $entities[] = $pricedetail->getCurrency();
            }
        }

        foreach ($providerPart->getAttachments() as $attachment) {
            $entities[] = $attachment->getAttachmentType();
        }

        foreach ($entities as $entity) {
            if ($entity !== null && $entity->getID() === null && !$this->isGranted('create', $entity)) {
                throw new \RuntimeException($this->translator->trans('info_providers.bulk_import.quick_apply.new_entity_not_allowed', [
                    '%name%' => $entity->getName(),
                ]));
            }
        }
    }

    /**
     * @param Part[] $parts
     */
    private function denyAccessUnlessPartsReadable(array $parts): void
    {
        foreach ($parts as $part) {
            $this->denyAccessUnlessGranted('read', $part);
        }
    }

    private function validateJobAccess(int $jobId): ?BulkInfoProviderImportJob
    {
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        $job = $this->entityManager->getRepository(BulkInfoProviderImportJob::class)->find($jobId);

        if (!$job) {
            return null;
        }

        if ($job->getCreatedBy() !== $this->getUser()) {
            return null;
        }

        return $job;
    }

    private function updatePartSearchResults(BulkInfoProviderImportJob $job, ?BulkSearchPartResultsDTO $newResults): void
    {
        if ($newResults === null) {
            return;
        }

        // Only deserialize and update if we have new results
        $allResults = $job->getSearchResults($this->entityManager);

        // Find and update the results for this specific part
        $allResults = $allResults->replaceResultsForPart($newResults);

        // Save updated results back to job
        $job->setSearchResults($allResults);
    }

    #[Route('/step1', name: 'bulk_info_provider_step1')]
    public function step1(Request $request): Response
    {
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        set_time_limit(600);

        $ids = $request->query->get('ids');
        if (!$ids) {
            $this->addFlash('error', 'No parts selected for bulk import');
            return $this->redirectToRoute('homepage');
        }

        $partIds = explode(',', $ids);
        $partRepository = $this->entityManager->getRepository(Part::class);
        $parts = $partRepository->getElementsFromIDArray($partIds);
        $this->denyAccessUnlessPartsReadable($parts);

        if (empty($parts)) {
            $this->addFlash('error', 'No valid parts found for bulk import');
            return $this->redirectToRoute('homepage');
        }

        // Validate against configured maximum
        if (count($parts) > $this->bulkImportMaxParts) {
            $this->addFlash('error', sprintf(
                'Too many parts selected (%d). Maximum allowed is %d parts per operation.',
                count($parts),
                $this->bulkImportMaxParts
            ));
            return $this->redirectToRoute('homepage');
        }

        if (count($parts) > ($this->bulkImportMaxParts / 2)) {
            $this->addFlash('warning', 'Processing ' . count($parts) . ' parts may take several minutes and could timeout. Consider processing smaller batches.');
        }

        // Generate field choices
        $fieldChoices = [
            'info_providers.bulk_search.field.mpn' => 'mpn',
            'info_providers.bulk_search.field.name' => 'name',
        ];

        // Add dynamic supplier fields
        $suppliers = $this->entityManager->getRepository(Supplier::class)->findAll();
        foreach ($suppliers as $supplier) {
            $supplierKey = strtolower(str_replace([' ', '-', '_'], '_', $supplier->getName()));
            $fieldChoices["Supplier: " . $supplier->getName() . " (SPN)"] = $supplierKey . '_spn';
        }

        // Initialize form with useful default mappings
        $initialData = [
            'field_mappings' => [
                ['field' => 'mpn', 'providers' => [], 'priority' => 1]
            ],
            'prefetch_details' => false
        ];

        $form = $this->createForm(GlobalFieldMappingType::class, $initialData, [
            'field_choices' => $fieldChoices
        ]);
        $form->handleRequest($request);

        $searchResults = null;

        if ($form->isSubmitted() && $form->isValid()) {
            $formData = $form->getData();
            $fieldMappingDtos = $this->convertFieldMappingsToDto($formData['field_mappings']);
            $prefetchDetails = $formData['prefetch_details'] ?? false;

            $user = $this->getUser();
            if (!$user instanceof User) {
                throw new \RuntimeException('User must be authenticated and of type User');
            }

            // Validate part count against configuration limit
            if (count($parts) > $this->bulkImportMaxParts) {
                $this->addFlash('error', "Too many parts selected. Maximum allowed: {$this->bulkImportMaxParts}");
                $partIds = array_map(static fn($part) => $part->getId(), $parts);
                return $this->redirectToRoute('bulk_info_provider_step1', ['ids' => implode(',', $partIds)]);
            }

            // Create and save the job
            $job = new BulkInfoProviderImportJob();
            $job->setFieldMappings($fieldMappingDtos);
            $job->setPrefetchDetails($prefetchDetails);
            $job->setCreatedBy($user);

            foreach ($parts as $part) {
                $jobPart = new BulkInfoProviderImportJobPart($job, $part);
                $job->addJobPart($jobPart);
            }

            $this->entityManager->persist($job);
            $this->entityManager->flush();

            try {
                $searchResultsDto = $this->bulkService->performBulkSearch($parts, $fieldMappingDtos, $prefetchDetails);

                // Save search results to job
                $job->setSearchResults($searchResultsDto);
                $job->markAsInProgress();
                $this->entityManager->flush();

                // Prefetch details if requested
                if ($prefetchDetails) {
                    $this->bulkService->prefetchDetailsForResults($searchResultsDto);
                }

                return $this->redirectToRoute('bulk_info_provider_step2', ['jobId' => $job->getId()]);

            } catch (\Exception $e) {
                $this->logger->error('Critical error during bulk import search', [
                    'job_id' => $job->getId(),
                    'error' => $e->getMessage(),
                    'exception' => $e
                ]);

                $this->entityManager->remove($job);
                $this->entityManager->flush();

                $this->addFlash('error', 'Search failed due to an error: ' . ProviderErrorMessage::fromException($e));
                $partIds = array_map(static fn($part) => $part->getId(), $parts);
                return $this->redirectToRoute('bulk_info_provider_step1', ['ids' => implode(',', $partIds)]);
            }
        }

        // Get existing in-progress jobs for current user
        $existingJobs = $this->entityManager->getRepository(BulkInfoProviderImportJob::class)
            ->findBy(['createdBy' => $this->getUser(), 'status' => BulkImportJobStatus::IN_PROGRESS], ['createdAt' => 'DESC'], 10);

        return $this->render('info_providers/bulk_import/step1.html.twig', [
            'form' => $form,
            'parts' => $parts,
            'search_results' => $searchResults,
            'existing_jobs' => $existingJobs,
            'fieldChoices' => $fieldChoices
        ]);
    }

    /**
     * Refreshes a set of parts from the info provider each of them was created with.
     *
     * This is the bulk version of the refresh button on a part: no search step is needed, as every part already
     * knows where it came from, so the job is created with its results filled in and the user lands directly in the
     * review step, where the parts can be applied one by one or all at once.
     *
     * The submitted form of the parts table is redirected to this (see PartsTableActionHandler), including its CSRF token.
     */
    #[Route('/refresh', name: 'bulk_info_provider_refresh', methods: ['POST'])]
    #[IsCsrfTokenValid('table_action', '_token')]
    public function refresh(Request $request): Response
    {
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        $ids = $request->request->getString('ids');
        if (!$ids) {
            $this->addFlash('error', 'No parts selected for bulk refresh');
            return $this->redirectToRoute('homepage');
        }

        $parts = $this->entityManager->getRepository(Part::class)->getElementsFromIDArray(explode(',', $ids));
        $this->denyAccessUnlessPartsReadable($parts);

        if ($parts === []) {
            $this->addFlash('error', 'No valid parts found for bulk refresh');
            return $this->redirectToRoute('homepage');
        }

        if (count($parts) > $this->bulkImportMaxParts) {
            $this->addFlash('error', sprintf(
                'Too many parts selected (%d). Maximum allowed is %d parts per operation.',
                count($parts),
                $this->bulkImportMaxParts
            ));
            return $this->redirectToRoute('homepage');
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new \RuntimeException('User must be authenticated and of type User');
        }

        $job = new BulkInfoProviderImportJob();
        $job->setCreatedBy($user);

        foreach ($parts as $part) {
            $job->addJobPart(new BulkInfoProviderImportJobPart($job, $part));
        }

        $this->entityManager->persist($job);
        $this->entityManager->flush();

        try {
            $job->setSearchResults($this->refreshResultsBuilder->build($parts));
            $job->markAsInProgress();
            $this->entityManager->flush();
        } catch (\Exception $e) {
            $this->logger->error('Critical error during bulk refresh', [
                'job_id' => $job->getId(),
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);

            $this->entityManager->remove($job);
            $this->entityManager->flush();

            $this->addFlash('error', 'Refresh failed due to an error: ' . ProviderErrorMessage::fromException($e));
            return $this->redirectToRoute('homepage');
        }

        return $this->redirectToRoute('bulk_info_provider_step2', ['jobId' => $job->getId()]);
    }

    #[Route('/manage', name: 'bulk_info_provider_manage')]
    public function manageBulkJobs(): Response
    {
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        // NOTE (security): Listing the jobs of ALL users here is intentional and NOT a vulnerability.
        // This page is a shared overview for everyone with the @info_providers.create_parts permission (it even
        // shows a "created by" column). A job only contains part names and info provider search results, which are
        // not sensitive for users that are allowed to create parts anyway. Every action on a single job
        // (step2, delete, stop, apply, research, ...) is still restricted to its owner via validateJobAccess().
        // The automatic removal below is only housekeeping of stale jobs without any results, so no data is lost.
        // See GHSA-76j6-3wg9-p4g2 and SECURITY.md. Please do not report this as a security issue.
        $allJobs = $this->entityManager->getRepository(BulkInfoProviderImportJob::class)
            ->findBy([], ['createdAt' => 'DESC']);

        // Check and auto-complete jobs that should be completed
        // Also clean up jobs with no results (failed searches)
        $updatedJobs = false;
        $jobsToDelete = [];

        foreach ($allJobs as $job) {
            if ($job->isAllPartsCompleted() && !$job->isCompleted()) {
                $job->markAsCompleted();
                $updatedJobs = true;
            }

            // Mark jobs with no results for deletion (failed searches or stale pending)
            if ($job->getResultCount() === 0 && ($job->isInProgress() || $job->isPending())) {
                $jobsToDelete[] = $job;
            }
        }

        // Delete failed jobs
        foreach ($jobsToDelete as $job) {
            $this->entityManager->remove($job);
            $updatedJobs = true;
        }

        // Flush changes if any jobs were updated
        if ($updatedJobs) {
            $this->entityManager->flush();

            if (!empty($jobsToDelete)) {
                $this->addFlash('info', 'Cleaned up ' . count($jobsToDelete) . ' failed job(s) with no results.');
            }
        }

        // Refetch after cleanup and split into active vs finished
        $allJobs = $this->entityManager->getRepository(BulkInfoProviderImportJob::class)
            ->findBy([], ['createdAt' => 'DESC']);

        $activeJobs = [];
        $finishedJobs = [];
        foreach ($allJobs as $job) {
            if ($job->isCompleted() || $job->isFailed() || $job->isStopped()) {
                $finishedJobs[] = $job;
            } else {
                $activeJobs[] = $job;
            }
        }

        return $this->render('info_providers/bulk_import/manage.html.twig', [
            'active_jobs' => $activeJobs,
            'finished_jobs' => $finishedJobs,
        ]);
    }

    #[Route('/job/{jobId}/delete', name: 'bulk_info_provider_delete', methods: ['DELETE'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function deleteJob(int $jobId): Response
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        // Only allow deletion of completed, failed, or stopped jobs
        if (!$job->isCompleted() && !$job->isFailed() && !$job->isStopped()) {
            return $this->json(['error' => 'Cannot delete active job'], 400);
        }

        $this->entityManager->remove($job);
        $this->entityManager->flush();

        return $this->json(['success' => true]);
    }

    #[Route('/job/{jobId}/stop', name: 'bulk_info_provider_stop', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function stopJob(int $jobId): Response
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        // Only allow stopping of pending or in-progress jobs
        if (!$job->canBeStopped()) {
            return $this->json(['error' => 'Cannot stop job in current status'], 400);
        }

        $job->markAsStopped();
        $this->entityManager->flush();

        return $this->json(['success' => true]);
    }


    #[Route('/step2/{jobId}', name: 'bulk_info_provider_step2')]
    public function step2(int $jobId): Response
    {
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        $job = $this->entityManager->getRepository(BulkInfoProviderImportJob::class)->find($jobId);

        if (!$job) {
            $this->addFlash('error', 'Bulk import job not found');
            return $this->redirectToRoute('bulk_info_provider_step1');
        }

        // Check if user owns this job
        if ($job->getCreatedBy() !== $this->getUser()) {
            $this->addFlash('error', 'Access denied to this bulk import job');
            return $this->redirectToRoute('bulk_info_provider_step1');
        }

        // Get the parts and deserialize search results
        $parts = $job->getJobParts()->map(fn($jobPart) => $jobPart->getPart())->toArray();
        $searchResults = $job->getSearchResults($this->entityManager);

        return $this->render('info_providers/bulk_import/step2.html.twig', [
            'job' => $job,
            'parts' => $parts,
            'search_results' => $searchResults,
        ]);
    }


    #[Route('/job/{jobId}/part/{partId}/mark-completed', name: 'bulk_info_provider_mark_completed', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function markPartCompleted(int $jobId, int $partId): Response
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        $job->markPartAsCompleted($partId);

        // Auto-complete job if all parts are done
        if ($job->isAllPartsCompleted() && !$job->isCompleted()) {
            $job->markAsCompleted();
        }

        $this->entityManager->flush();

        return $this->json([
            'success' => true,
            'progress' => $job->getProgressPercentage(),
            'completed_count' => $job->getCompletedPartsCount(),
            'total_count' => $job->getPartCount(),
            'job_completed' => $job->isCompleted()
        ]);
    }

    #[Route('/job/{jobId}/part/{partId}/mark-skipped', name: 'bulk_info_provider_mark_skipped', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function markPartSkipped(int $jobId, int $partId, Request $request): Response
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        $reason = $request->request->get('reason', '');
        $job->markPartAsSkipped($partId, $reason);

        // Auto-complete job if all parts are done
        if ($job->isAllPartsCompleted() && !$job->isCompleted()) {
            $job->markAsCompleted();
        }

        $this->entityManager->flush();

        return $this->json([
            'success' => true,
            'progress' => $job->getProgressPercentage(),
            'completed_count' => $job->getCompletedPartsCount(),
            'skipped_count' => $job->getSkippedPartsCount(),
            'total_count' => $job->getPartCount(),
            'job_completed' => $job->isCompleted()
        ]);
    }

    #[Route('/job/{jobId}/part/{partId}/mark-pending', name: 'bulk_info_provider_mark_pending', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function markPartPending(int $jobId, int $partId): Response
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        $job->markPartAsPending($partId);
        $this->entityManager->flush();

        return $this->json([
            'success' => true,
            'progress' => $job->getProgressPercentage(),
            'completed_count' => $job->getCompletedPartsCount(),
            'skipped_count' => $job->getSkippedPartsCount(),
            'total_count' => $job->getPartCount(),
            'job_completed' => $job->isCompleted()
        ]);
    }

    #[Route('/job/{jobId}/part/{partId}/research', name: 'bulk_info_provider_research_part', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function researchPart(int $jobId, int $partId): JsonResponse
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        $part = $this->entityManager->getRepository(Part::class)->find($partId);
        if (!$part) {
            return $this->createErrorResponse('Part not found', 404, ['part_id' => $partId]);
        }

        if (!$job->getJobParts()->exists(static fn(int $key, BulkInfoProviderImportJobPart $jobPart): bool => $jobPart->getPart() === $part)) {
            return $this->createErrorResponse('Part does not belong to this job', 404, ['job_id' => $jobId, 'part_id' => $partId]);
        }
        $this->denyAccessUnlessGranted('read', $part);

        // Only refresh if the entity might be stale (optional optimization)
        if ($this->entityManager->getUnitOfWork()->isScheduledForUpdate($part)) {
            $this->entityManager->refresh($part);
        }

        try {
            // Use the job's field mappings to perform the search
            $fieldMappingDtos = $job->getFieldMappings();
            $prefetchDetails = $job->isPrefetchDetails();

            $searchResultsDto = $this->bulkService->performBulkSearch([$part], $fieldMappingDtos, $prefetchDetails);

            // Update the job's search results for this specific part efficiently
            $this->updatePartSearchResults($job, $searchResultsDto[0] ?? null);

            // Prefetch details if requested
            if ($prefetchDetails) {
                $this->bulkService->prefetchDetailsForResults($searchResultsDto);
            }

            $this->entityManager->flush();

            // Return the new results for this part
            $newResults = $searchResultsDto[0] ?? null;

            return $this->json([
                'success' => true,
                'part_id' => $partId,
                'results_count' => $newResults ? $newResults->getResultCount() : 0,
                'errors_count' => $newResults ? $newResults->getErrorCount() : 0,
                'message' => 'Part research completed successfully'
            ]);

        } catch (\Exception $e) {
            return $this->createErrorResponse(
                'Research failed: ' . ProviderErrorMessage::fromException($e),
                500,
                [
                    'job_id' => $jobId,
                    'part_id' => $partId,
                    'exception' => $e->getMessage()
                ]
            );
        }
    }

    #[Route('/job/{jobId}/part/{partId}/quick-apply', name: 'bulk_info_provider_quick_apply', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function quickApply(
        int $jobId,
        int $partId,
        Request $request,
        PartInfoRetriever $infoRetriever,
        PartMerger $partMerger
    ): JsonResponse {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        /** @var Part $part */
        $part = $this->entityManager->getRepository(Part::class)->find($partId);
        if (!$part) {
            return $this->createErrorResponse('Part not found', 404, ['part_id' => $partId]);
        }

        $this->denyAccessUnlessGranted('edit', $part);

        // Get provider key/id from request body, or fall back to top search result
        $body = $request->toArray();
        $providerKey = $body['providerKey'] ?? null;
        $providerId = $body['providerId'] ?? null;

        if (!$providerKey || !$providerId) {
            $searchResults = $job->getSearchResults($this->entityManager);
            foreach ($searchResults->partResults as $partResult) {
                if ($partResult->part->getId() === $partId) {
                    $sorted = $partResult->getResultsSortedByPriority();
                    if (!empty($sorted)) {
                        $providerKey = $sorted[0]->searchResult->provider_key;
                        $providerId = $sorted[0]->searchResult->provider_id;
                    }
                    break;
                }
            }
        }

        if (!$providerKey || !$providerId) {
            return $this->createErrorResponse('No search result available for this part', 400, ['part_id' => $partId]);
        }

        try {
            $dto = $infoRetriever->getDetails($providerKey, $providerId);
            $providerPart = $infoRetriever->dtoToPart($dto);
            $this->denyUnlessNewProviderEntitiesAllowed($part, $providerPart);
            $partMerger->merge($part, $providerPart);

            $this->persistNewProviderEntities($part);

            try {
                $this->entityManager->flush();
            } catch (ORMInvalidArgumentException $exception) {
                if (str_contains($exception->getMessage(), 'not configured to cascade persist operations')) {
                    throw new \RuntimeException('Failed to persist merged part, as it would create new datastructures! Review the provider data by yourself.');
                }

                throw $exception; // Re-throw if it's a different ORM error
            }

            $job->markPartAsCompleted($partId);
            if ($job->isAllPartsCompleted() && !$job->isCompleted()) {
                $job->markAsCompleted();
            }

            $this->entityManager->flush();


            return $this->json([
                'success' => true,
                'message' => $this->translator->trans('info_providers.bulk_import.quick_apply.success', ['%name%' => $part->getName()]),
                'part_id' => $partId,
                'provider_key' => $providerKey,
                'provider_id' => $providerId,
                'progress' => $job->getProgressPercentage(),
                'completed_count' => $job->getCompletedPartsCount(),
                'total_count' => $job->getPartCount(),
                'job_completed' => $job->isCompleted(),
            ]);
        } catch (\Exception $e) {
            $this->logger->error($e);

            return $this->createErrorResponse(
                'Quick apply failed: ' . ProviderErrorMessage::fromException($e),
                500,
                ['job_id' => $jobId, 'part_id' => $partId, 'exception' => $e->getMessage()]
            );
        }
    }

    #[Route('/job/{jobId}/quick-apply-all', name: 'bulk_info_provider_quick_apply_all', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function quickApplyAll(
        int $jobId,
        PartInfoRetriever $infoRetriever,
        PartMerger $partMerger
    ): JsonResponse {
        set_time_limit(600);

        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        $searchResults = $job->getSearchResults($this->entityManager);
        $applied = 0;
        $failed = 0;
        $noResults = 0;
        $errors = [];

        foreach ($job->getJobParts() as $jobPart) {
            if ($jobPart->isCompleted() || $jobPart->isSkipped()) {
                continue;
            }

            $part = $jobPart->getPart();

            if (!$this->isGranted('edit', $part)) {
                $errors[] = $this->translator->trans('info_providers.bulk_import.quick_apply_all.no_permission', ['%name%' => $part->getName()]);
                $failed++;
                continue;
            }

            // Find top search result for this part
            $providerKey = null;
            $providerId = null;
            foreach ($searchResults->partResults as $partResult) {
                if ($partResult->part->getId() === $part->getId()) {
                    $sorted = $partResult->getResultsSortedByPriority();
                    if (!empty($sorted)) {
                        $providerKey = $sorted[0]->searchResult->provider_key;
                        $providerId = $sorted[0]->searchResult->provider_id;
                    }
                    break;
                }
            }

            if (!$providerKey || !$providerId) {
                $noResults++;
                continue;
            }

            try {
                $dto = $infoRetriever->getDetails($providerKey, $providerId);
                $providerPart = $infoRetriever->dtoToPart($dto);

                //Check this before merging, as a merged part referencing a new footprint would make every following flush fail
                if ($part->getFootprint() === null && $providerPart->getFootprint() !== null && $providerPart->getFootprint()->getID() === null) {
                    throw new \RuntimeException('Failed to persist merged part, as it would create new datastructures! Review the provider data by yourself.');
                }

                $this->denyUnlessNewProviderEntitiesAllowed($part, $providerPart);

                $partMerger->merge($part, $providerPart);
                $this->persistNewProviderEntities($part);
                $this->entityManager->flush();

                $job->markPartAsCompleted($part->getId());
                $applied++;
            } catch (\Exception $e) {
                $this->logger->error('Quick apply failed for part', [
                    'part_id' => $part->getId(),
                    'part_name' => $part->getName(),
                    'error' => $e->getMessage(),
                ]);
                $errors[] = $this->translator->trans('info_providers.bulk_import.quick_apply_all.part_failed', [
                    '%name%' => $part->getName(),
                    '%error%' => ProviderErrorMessage::fromException($e),
                ]);
                $failed++;
            }
        }

        if ($job->isAllPartsCompleted() && !$job->isCompleted()) {
            $job->markAsCompleted();
        }
        $this->entityManager->flush();

        return $this->json([
            'success' => true,
            'applied' => $applied,
            'failed' => $failed,
            'no_results' => $noResults,
            'errors' => $errors,
            'message' => sprintf('Applied to %d parts, %d failed, %d had no results', $applied, $failed, $noResults),
            'progress' => $job->getProgressPercentage(),
            'completed_count' => $job->getCompletedPartsCount(),
            'total_count' => $job->getPartCount(),
            'job_completed' => $job->isCompleted(),
        ]);
    }

    #[Route('/job/{jobId}/research-all', name: 'bulk_info_provider_research_all', methods: ['POST'])]
    #[IsCsrfTokenValid('bulk_info_provider_import', 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    public function researchAllParts(int $jobId): JsonResponse
    {
        $job = $this->validateJobAccess($jobId);
        if (!$job) {
            return $this->createErrorResponse('Job not found or access denied', 404, ['job_id' => $jobId]);
        }

        // Get all parts that are not completed or skipped
        $parts = [];
        foreach ($job->getJobParts() as $jobPart) {
            if (!$jobPart->isCompleted() && !$jobPart->isSkipped()) {
                $parts[] = $jobPart->getPart();
            }
        }

        if (empty($parts)) {
            return $this->json([
                'success' => true,
                'message' => 'No parts to research',
                'researched_count' => 0
            ]);
        }

        try {
            $fieldMappingDtos = $job->getFieldMappings();
            $prefetchDetails = $job->isPrefetchDetails();

            // Process in batches to reduce memory usage for large operations
            $allResults = new BulkSearchResponseDTO(partResults: []);
            $batches = array_chunk($parts, $this->bulkImportBatchSize);

            foreach ($batches as $batch) {
                $batchResultsDto = $this->bulkService->performBulkSearch($batch, $fieldMappingDtos, $prefetchDetails);
                $allResults =  BulkSearchResponseDTO::merge($allResults, $batchResultsDto);

                // Properly manage entity manager memory without losing state
                $jobId = $job->getId();
                //$this->entityManager->clear(); //TODO: This seems to cause problems with the user relation, when trying to flush later
                $job = $this->entityManager->find(BulkInfoProviderImportJob::class, $jobId);
            }

            // Update the job's search results
            $job->setSearchResults($allResults);

            // Prefetch details if requested
            if ($prefetchDetails) {
                $this->bulkService->prefetchDetailsForResults($allResults);
            }

            $this->entityManager->flush();

            return $this->json([
                'success' => true,
                'researched_count' => count($parts),
                'message' => sprintf('Successfully researched %d parts', count($parts))
            ]);

        } catch (\Exception $e) {
            return $this->createErrorResponse(
                'Bulk research failed: ' . ProviderErrorMessage::fromException($e),
                500,
                [
                    'job_id' => $jobId,
                    'part_count' => count($parts),
                    'exception' => $e->getMessage()
                ]
            );
        }
    }
}
