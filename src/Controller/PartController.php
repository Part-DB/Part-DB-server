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

use App\Services\InfoProviderSystem\ProviderErrorMessage;
use App\Entity\InfoProviderSystem\BulkInfoProviderImportJob;
use App\Controller\Helpers\SafeRedirectTrait;
use App\DataTables\LogDataTable;
use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Exceptions\StockConflictException;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\ProjectSystem\Project;
use App\Exceptions\AttachmentDownloadException;
use App\Form\Part\PartBaseType;
use App\Form\Part\PartLotType;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Services\Attachments\GeneratedImageAttachmentHelper;
use App\Services\Attachments\PartPreviewGenerator;
use App\Services\EntityMergers\Mergers\PartMerger;
use App\Services\InfoProviderSystem\PartInfoRetriever;
use App\Services\InfoProviderSystem\Providers\AIDocumentProvider;
use App\Services\InfoProviderSystem\UploadedDocumentAttachmentHelper;
use App\Services\InfoProviderSystem\Providers\InfoProviderInterface;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\LogSystem\HistoryHelper;
use App\Services\LogSystem\TimeTravel;
use App\Services\Parameters\ParameterExtractor;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\Parts\PricedetailHelper;
use App\Services\ProjectSystem\ProjectBuildPartHelper;
use App\Settings\BehaviorSettings\PartInfoSettings;
use App\Settings\MiscSettings\IpnSuggestSettings;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Omines\DataTablesBundle\DataTableFactory;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Symfony\Component\Translation\t;

#[Route(path: '/part')]
final class PartController extends AbstractController
{
    use SafeRedirectTrait;

    public function __construct(
        private readonly PricedetailHelper $pricedetailHelper,
        private readonly PartPreviewGenerator $partPreviewGenerator,
        private readonly TranslatorInterface $translator,
        private readonly AttachmentSubmitHandler $attachmentSubmitHandler,
        private readonly EntityManagerInterface $em,
        private readonly EventCommentHelper $commentHelper,
        private readonly PartInfoSettings $partInfoSettings,
        private readonly IpnSuggestSettings $ipnSuggestSettings,
    ) {
    }

    /**
     *
     * @throws Exception
     */
    #[Route(path: '/{id}/info/{timestamp}', name: 'part_info')]
    #[Route(path: '/{id}', requirements: ['id' => '\d+'])]
    public function show(
        Part $part,
        Request $request,
        TimeTravel $timeTravel,
        HistoryHelper $historyHelper,
        DataTableFactory $dataTable,
        ParameterExtractor $parameterExtractor,
        PartLotWithdrawAddHelper $withdrawAddHelper,
        ?string $timestamp = null
    ): Response {
        $this->denyAccessUnlessGranted('read', $part);

        $timeTravel_timestamp = null;
        $current_projects_shown = false;
        if (null !== $timestamp) {
            $this->denyAccessUnlessGranted('show_history', $part);
            $timeTravel_timestamp = TimeTravel::parseTimestamp($timestamp);
            $current_projects_shown = $timeTravel->revertEntityToTimestamp($part, $timeTravel_timestamp)
                ->isCollectionKept($part, 'project_bom_entries');
        }

        if ($this->isGranted('show_history', $part)) {
            $table = $dataTable->createFromType(LogDataTable::class, [
                'filter_elements' => $historyHelper->getAssociatedElements($part),
                'mode' => 'element_history',
            ], ['pageLength' => 10])
                ->handleRequest($request);

            if ($table->isCallback()) {
                return $table->getResponse();
            }
        } else {
            $table = null;
        }

        // Build the add-lot form for the INFO page modal (only when not in time-travel mode)
        $addLotForm = null;
        $moveNewLotForm = null;
        if ($timeTravel_timestamp === null) {
            $newLot = new PartLot();
            $newLot->setPart($part);
            if ($this->isGranted('edit', $part)) {
                $addLotForm = $this->createForm(PartLotType::class, $newLot, [
                    'measurement_unit' => $part->getPartUnit(),
                    'action' => $this->generateUrl('part_lot_add', ['id' => $part->getID()]),
                ]);
            }

            if ($this->isGranted('create', $newLot) && $this->isGranted('move', $newLot)) {
                $moveNewLotForm = $this->createForm(PartLotType::class, $newLot, [
                    'measurement_unit' => $part->getPartUnit(),
                    //CSRF is already covered by the outer withdraw/move form's token
                    'csrf_protection' => false,
                ]);
            }
        }

        return $this->render(
            'parts/info/show_part_info.html.twig',
            [
                'part' => $part,
                'datatable' => $table,
                'pricedetail_helper' => $this->pricedetailHelper,
                'pictures' => $this->partPreviewGenerator->getPreviewAttachments($part),
                'timeTravel' => $timeTravel_timestamp,
                'current_projects_shown' => $current_projects_shown,
                'description_params' => $this->partInfoSettings->extractParamsFromDescription ? $parameterExtractor->extractParameters($part->getDescription()) : [],
                'comment_params' => $this->partInfoSettings->extractParamsFromNotes ? $parameterExtractor->extractParameters($part->getComment()) : [],
                'withdraw_add_helper' => $withdrawAddHelper,
                'highlightLotId' => $request->query->getInt('highlightLot', 0),
                'add_lot_form' => $addLotForm,
                'move_new_lot_form' => $moveNewLotForm,
            ]
        );
    }

    #[Route(path: '/{id}/add_lot', name: 'part_lot_add', methods: ['POST'])]
    public function addLot(Part $part, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('edit', $part);

        $newLot = new PartLot();
        $newLot->setPart($part);

        $form = $this->createForm(PartLotType::class, $newLot, [
            'measurement_unit' => $part->getPartUnit(),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($newLot);
            $em->flush();
            $this->addFlash('success', 'part.edited_flash');
            return $this->redirectToRoute('part_info', [
                'id' => $part->getID(),
                'highlightLot' => $newLot->getID(),
            ]);
        }

        $this->addFlash('error', 'part.created_flash.invalid');
        return $this->redirectToRoute('part_info', ['id' => $part->getID()]);
    }

    #[Route(path: '/{id}/edit', name: 'part_edit')]
    public function edit(Part $part, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit', $part);

        // Check if this is part of a bulk import job
        $jobId = $request->query->get('jobId');
        $bulkJob = null;
        if ($jobId) {
            $bulkJob = $this->em->getRepository(BulkInfoProviderImportJob::class)->find($jobId);
            // Verify user owns this job
            if ($bulkJob && $bulkJob->getCreatedBy() !== $this->getUser()) {
                $bulkJob = null;
            }
        }

        return $this->renderPartForm('edit', $request, $part, [], [
            'bulk_job' => $bulkJob
        ]);
    }

    #[Route(path: '/{id}/generate_image', name: 'part_generate_image', methods: ['POST'])]
    #[IsCsrfTokenValid(new Expression("'generate_image' ~ args['part'].getID()"), '_token')]
    public function generateImage(Part $part, Request $request, GeneratedImageAttachmentHelper $helper): Response
    {
        $this->denyAccessUnlessGranted('edit', $part);

        $ajax = $request->isXmlHttpRequest();

        $svg = (string) $request->request->get('svg', '');
        //Basic guard: the payload must look like an SVG image (it is sanitized again on storage)
        if ($svg === '' || !str_contains($svg, '<svg')) {
            return $this->generateImageResult($part, false, 'part.generate_image.flash.invalid', $ajax);
        }

        $name = trim((string) $request->request->get('name', ''));
        $setAsPreview = $request->request->getBoolean('preview', true);
        $overwrite = $request->request->getBoolean('overwrite', false);

        //Guard the persistence so a storage/validation failure shows a flash instead of a 500.
        try {
            $helper->attachSvgToPart($part, $svg, $name !== '' ? $name : 'Generated image', $setAsPreview, $overwrite);
            $this->commentHelper->setMessage('Generated component image');
            $this->em->flush();
        } catch (\Throwable) {
            return $this->generateImageResult($part, false, 'part.generate_image.flash.invalid', $ajax);
        }

        return $this->generateImageResult($part, true, 'part.generate_image.flash.success', $ajax);
    }

    /**
     * Writes the KiCad/EDA fields (symbol, footprint, reference prefix) of a part. Used by the bulk
     * image generator to assign EDA settings to a whole assortment at once.
     */
    #[Route(path: '/{id}/set_eda', name: 'part_set_eda', methods: ['POST'])]
    #[IsCsrfTokenValid(new Expression("'set_eda' ~ args['part'].getID()"), '_token')]
    public function setEda(Part $part, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit', $part);

        $eda = $part->getEdaInfo();
        if ($request->request->has('kicad_symbol')) {
            $eda->setKicadSymbol(trim((string) $request->request->get('kicad_symbol')) ?: null);
        }
        if ($request->request->has('reference_prefix')) {
            $eda->setReferencePrefix(trim((string) $request->request->get('reference_prefix')) ?: null);
        }
        if ($request->request->has('kicad_footprint')) {
            $eda->setKicadFootprint(trim((string) $request->request->get('kicad_footprint')) ?: null);
        }

        $ajax = $request->isXmlHttpRequest();
        try {
            $this->commentHelper->setMessage('Bulk EDA settings');
            $this->em->flush();
        } catch (\Throwable) {
            return $ajax
                ? $this->json(['success' => false], Response::HTTP_UNPROCESSABLE_ENTITY)
                : $this->redirectToRoute('part_info', ['id' => $part->getID()]);
        }

        return $ajax
            ? $this->json(['success' => true])
            : $this->redirectToRoute('part_info', ['id' => $part->getID()]);
    }

    /**
     * Returns the outcome of a generate-image request as JSON (for the modal/AJAX flow) or as a
     * flash + redirect (for a normal form submit).
     */
    private function generateImageResult(Part $part, bool $success, string $messageKey, bool $ajax): Response
    {
        if ($ajax) {
            return $this->json([
                'success' => $success,
                'message' => $this->translator->trans($messageKey),
            ], $success ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->addFlash($success ? 'success' : 'error', $messageKey);

        return $this->redirectToRoute('part_info', ['id' => $part->getID()]);
    }

    #[Route(path: '/{id}/bulk-import-complete/{jobId}', name: 'part_bulk_import_complete', methods: ['POST'])]
    #[IsCsrfTokenValid(new Expression("'bulk_complete_' ~ args['part'].getID()"), '_token')]
    public function markBulkImportComplete(Part $part, int $jobId, Request $request): Response
    {
        $this->denyAccessUnlessGranted('edit', $part);

        $bulkJob = $this->em->getRepository(BulkInfoProviderImportJob::class)->find($jobId);
        if (!$bulkJob || $bulkJob->getCreatedBy() !== $this->getUser()) {
            throw $this->createNotFoundException('Bulk import job not found');
        }

        $bulkJob->markPartAsCompleted($part->getId());
        $this->em->persist($bulkJob);
        $this->em->flush();

        $this->addFlash('success', 'Part marked as completed in bulk import');

        return $this->redirectToRoute('bulk_info_provider_step2', ['jobId' => $jobId]);
    }

    #[Route(path: '/{id}/delete', name: 'part_delete', methods: ['DELETE'])]
    #[IsCsrfTokenValid(new Expression("'delete' ~ args['part'].getID()"), '_token')]
    public function delete(Request $request, Part $part): RedirectResponse
    {
        $this->denyAccessUnlessGranted('delete', $part);

        //A part with lots that still have active reservations for planned builds must not be deleted
        if ($part->hasReservations()) {
            $this->addFlash('error', 'part.delete.blocked_by_reservations');

            return $this->redirectToRoute('part_info', ['id' => $part->getID()]);
        }

        $this->commentHelper->setMessage($request->request->get('log_comment', null));

        //Remove part
        $this->em->remove($part);

        //Flush changes
        $this->em->flush();

        $this->addFlash('success', 'part.deleted');

        return $this->redirectToRoute('homepage');
    }

    #[Route(path: '/new', name: 'part_new')]
    #[Route(path: '/{id}/clone', name: 'part_clone')]
    #[Route(path: '/new_build_part/{project_id}', name: 'part_new_build_part')]
    public function new(
        Request $request,
        EntityManagerInterface $em,
        TranslatorInterface $translator,
        AttachmentSubmitHandler $attachmentSubmitHandler,
        ProjectBuildPartHelper $projectBuildPartHelper,
        IpnSuggestSettings $ipnSuggestSettings,
        #[MapEntity(mapping: ['id' => 'id'])] ?Part $part = null,
        #[MapEntity(mapping: ['project_id' => 'id'])] ?Project $project = null
    ): Response {

        if ($part instanceof Part) {
            //Clone part
            $new_part = clone $part;
            //The IPN must be unique, so it can not be reused, except if a suffix gets appended to it automatically
            if (!$ipnSuggestSettings->autoAppendSuffix) {
                $new_part->setIpn(null);
            }
        } elseif ($project instanceof Project) {
            //Initialize a new part for a build part from the given project
            //Ensure that the project has not already a build part
            if ($project->getBuildPart() instanceof Part) {
                $this->addFlash('error', 'part.new_build_part.error.build_part_already_exists');
                return $this->redirectToRoute('part_edit', ['id' => $project->getBuildPart()->getID()]);
            }
            $new_part = $projectBuildPartHelper->getPartInitialization($project);
        } else { //Create an empty part from scratch
            $new_part = new Part();
        }

        $this->denyAccessUnlessGranted('create', $new_part);

        $cid = $request->query->get('category');
        $category = $cid ? $em->find(Category::class, $cid) : null;
        if ($category instanceof Category && !$new_part->getCategory() instanceof Category) {
            $new_part->setCategory($category);
            $new_part->setDescription($category->getDefaultDescription());
            $new_part->setComment($category->getDefaultComment());
        }

        $fid = $request->query->get('footprint');
        $footprint = $fid ? $em->find(Footprint::class, $fid) : null;
        if ($footprint instanceof Footprint && !$new_part->getFootprint() instanceof Footprint) {
            $new_part->setFootprint($footprint);
        }

        $mid = $request->query->get('manufacturer');
        $manufacturer = $mid ? $em->find(Manufacturer::class, $mid) : null;
        if ($manufacturer instanceof Manufacturer && !$new_part->getManufacturer() instanceof Manufacturer) {
            $new_part->setManufacturer($manufacturer);
        }

        $store_id = $request->query->get('storelocation');
        $storelocation = $store_id ? $em->find(StorageLocation::class, $store_id) : null;
        if ($storelocation instanceof StorageLocation && $new_part->getPartLots()->isEmpty()) {
            $partLot = new PartLot();
            $partLot->setStorageLocation($storelocation);
            $partLot->setInstockUnknown(true);
            $new_part->addPartLot($partLot);
        }

        $supplier_id = $request->query->get('supplier');
        $supplier = $supplier_id ? $em->find(Supplier::class, $supplier_id) : null;
        if ($supplier instanceof Supplier && $new_part->getOrderdetails()->isEmpty()) {
            $orderdetail = new Orderdetail();
            $orderdetail->setSupplier($supplier);
            $new_part->addOrderdetail($orderdetail);
        }

        return $this->renderPartForm('new', $request, $new_part);
    }

    #[Route('/from_info_provider/{providerKey}/{providerId}/create', name: 'info_providers_create_part', requirements: ['providerId' => '.+'])]
    public function createFromInfoProvider(Request $request, string $providerKey, string $providerId, PartInfoRetriever $infoRetriever,
        UploadedDocumentAttachmentHelper $uploadedDocumentAttachmentHelper, LoggerInterface $exceptionLogger): Response
    {
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        //Force info providers to not use cache, when retrieving part details for creating a new part, because otherwise we might end up with outdated information
        $no_cache = $request->query->getBoolean('no_cache', false);
        $skip_delegation = $request->query->getBoolean('skip_delegation', false);
        $submitted_page_token = $request->query->getString('submitted_page_token');

        try {
            $dto = $infoRetriever->getDetails($providerKey, $providerId, [
                InfoProviderInterface::OPTION_NO_CACHE => $no_cache,
                InfoProviderInterface::OPTION_SKIP_DELEGATION => $skip_delegation,
                InfoProviderInterface::OPTION_SUBMITTED_PAGE_TOKEN => $submitted_page_token,
            ]);
        } catch (ClientException|ServerException|TransportException $e) {
            return $this->handleInfoProviderException($e, $request, $exceptionLogger);
        }
        $new_part = $infoRetriever->dtoToPart($dto);

        //A part created from an uploaded file gets this file as attachment. The provider ID is the token of the file,
        //so the attachment is added again when the form is submitted, and its file is only stored on saving.
        if ($providerKey === AIDocumentProvider::PROVIDER_KEY
            && $uploadedDocumentAttachmentHelper->attachToPart($new_part, $providerId) === null) {
            $this->addFlash('warning', t('info_providers.from_file.not_attached'));
        }

        if ($new_part->getCategory() === null || $new_part->getCategory()->getID() === null) {
            $this->addFlash('warning', t("part.create_from_info_provider.no_category_yet"));
        }

        $lotAmount = $request->query->get('lotAmount');
        $lotName = $request->query->get('lotName');
        $lotUserBarcode = $request->query->get('lotUserBarcode');

        if ($lotAmount !== null || $lotName !== null || $lotUserBarcode !== null) {
            $partLot = new PartLot();
            $partLot->setAmount($lotAmount !== null ? (float)$lotAmount : 0);
            $partLot->setDescription($lotName !== null ? (string)$lotName : '');
            $partLot->setUserBarcode($lotUserBarcode !== null ? (string)$lotUserBarcode : '');

            $new_part->addPartLot($partLot);

            $this->addFlash('notice', t('part.create_from_info_provider.lot_filled_from_barcode'));

        }


        return $this->renderPartForm('new', $request, $new_part, [
            'info_provider_dto' => $dto,
        ]);
    }

    /**
     * Shows a meaningful error message, when the info provider could not be reached or returned an error,
     * and redirects the user back to the page they came from (or the info provider search).
     */
    private function handleInfoProviderException(ClientException|ServerException|TransportException $e, Request $request,
        LoggerInterface $exceptionLogger): RedirectResponse
    {
        $exceptionLogger->error('Error while retrieving part details from info provider: ' . $e->getMessage(), ['exception' => $e]);

        if ($e instanceof ServerException) {
            $this->addFlash('error', t('info_providers.error.server_exception', [
                '%status%' => $e->getResponse()->getStatusCode(),
                '%host%' => parse_url((string) $e->getResponse()->getInfo('url'), PHP_URL_HOST) ?? '',
            ]));
        } elseif ($e instanceof ClientException) {
            $this->addFlash('error', t('info_providers.search.error.client_exception'));
            $this->addFlash('error', ProviderErrorMessage::fromException($e));
        } else {
            $this->addFlash('error', t('info_providers.search.error.transport_exception'));
        }

        //Only redirect back to pages of this Part-DB instance, to prevent open redirects
        $referer = $request->headers->get('referer');
        if (is_string($referer) && str_starts_with($referer, $request->getSchemeAndHttpHost() . '/')) {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('info_providers_search');
    }

    #[Route('/{target}/merge/{other}', name: 'part_merge')]
    public function merge(Request $request, Part $target, Part $other, PartMerger $partMerger): Response
    {
        $this->denyAccessUnlessGranted('edit', $target);
        $this->denyAccessUnlessGranted('delete', $other);

        //The other part gets deleted afterwards, so this would delete the part itself
        if ($target === $other) {
            $this->addFlash('error', 'part.merge.flash.same_part');
            return $this->redirectToRoute('part_info', ['id' => $target->getID()]);
        }

        $conflict = $this->getBuildPartMergeConflict($target, $other);
        if ($conflict !== null) {
            $this->addFlash('error', $conflict);
            return $this->redirectToRoute('part_info', ['id' => $target->getID()]);
        }

        //Save the old name of the target part for the template
        $target_name = $target->getName();

        $this->addFlash('notice', t('part.merge.flash.please_review'));

        $merged = $partMerger->merge($target, $other);
        return $this->renderPartForm('merge', $request, $merged, [], [
            'tname_before' => $target_name,
            'other_part' => $other,
        ]);
    }

    /**
     * Checks if the given parts can not be merged, because at least one of them represents the builds of a project.
     * @return string|null The translation key of the reason, or null if the parts can be merged
     */
    private function getBuildPartMergeConflict(Part $target, Part $other): ?string
    {
        //A part can only represent the builds of one project, so the other project would lose its build part
        if ($target->isProjectBuildPart() && $other->isProjectBuildPart()) {
            return 'part.merge.flash.both_are_build_parts';
        }

        //The merged part would be used in the BOM of the project it represents the builds of
        foreach ([[$target, $other], [$other, $target]] as [$build_part, $used_part]) {
            if ($build_part->isProjectBuildPart() && in_array($build_part->getBuiltProject(), $used_part->getProjects(), true)) {
                return 'part.merge.flash.build_part_used_in_own_project';
            }
        }

        return null;
    }

    #[Route(path: '/{id}/from_info_provider/{providerKey}/{providerId}/update', name: 'info_providers_update_part', requirements: ['providerId' => '.+'])]
    public function updateFromInfoProvider(
        Part $part,
        Request $request,
        string $providerKey,
        string $providerId,
        PartInfoRetriever $infoRetriever,
        PartMerger $partMerger,
        LoggerInterface $exceptionLogger,
    ): Response {
        $this->denyAccessUnlessGranted('edit', $part);
        $this->denyAccessUnlessGranted('@info_providers.create_parts');

        //Force info providers to not use cache, when retrieving part details for creating a new part, because otherwise we might end up with outdated information
        $no_cache = $request->query->getBoolean('no_cache', false);

        //Save the old name of the target part for the template
        $old_name = $part->getName();

        try {
            $dto = $infoRetriever->getDetails($providerKey, $providerId, [InfoProviderInterface::OPTION_NO_CACHE => $no_cache]);
        } catch (ClientException|ServerException|TransportException $e) {
            return $this->handleInfoProviderException($e, $request, $exceptionLogger);
        }
        $provider_part = $infoRetriever->dtoToPart($dto);

        $part = $partMerger->merge($part, $provider_part);

        $this->addFlash('notice', t('part.merge.flash.please_review'));

        // Check if this is part of a bulk import job
        $jobId = $request->query->get('jobId');
        $bulkJob = null;
        if ($jobId) {
            $bulkJob = $this->em->getRepository(BulkInfoProviderImportJob::class)->find($jobId);
            // Verify user owns this job
            if ($bulkJob && $bulkJob->getCreatedBy() !== $this->getUser()) {
                $bulkJob = null;
            }
        }

        return $this->renderPartForm('update_from_ip', $request, $part, [
            'info_provider_dto' => $dto,
        ], [
            'tname_before' => $old_name,
            'bulk_job' => $bulkJob
        ]);
    }

    /**
     * This function provides a common implementation for methods, which use the part form.
     * @param  Request  $request
     * @param  Part  $data
     * @param  array  $form_options
     * @return Response
     */
    private function renderPartForm(string $mode, Request $request, Part $data, array $form_options = [], array $merge_infos = []): Response
    {
        //Ensure that mode is either 'new' or 'edit
        if (!in_array($mode, ['new', 'edit', 'merge', 'update_from_ip'], true)) {
            throw new \InvalidArgumentException('Invalid mode given');
        }

        $new_part = $data;

        //Snapshot the part lots before the form (whose partLots CollectionType allows deleting rows) mutates
        //the collection, so we can detect afterward whether a lot with active reservations was removed.
        $partLotsBeforeSubmit = $new_part->getPartLots()->toArray();

        $form = $this->createForm(PartBaseType::class, $new_part, $form_options);

        //The other part gets deleted by the merge, so its IPN and the barcodes of its lots must not count as used, when
        //the form is validated. They are restored directly afterward, so that the log entries of the deletion contain them.
        $other_part = $mode === 'merge' ? ($merge_infos['other_part'] ?? null) : null;
        $other_ipn = $other_part?->getIpn();
        $other_part?->setIpn(null);
        $other_lots = $other_part?->getPartLots()->toArray() ?? [];
        $other_barcodes = array_map(static fn(PartLot $lot): ?string => $lot->getUserBarcode(), $other_lots);
        array_walk($other_lots, static fn(PartLot $lot) => $lot->setUserBarcode(null));
        $form->handleRequest($request);
        $other_part?->setIpn($other_ipn);
        array_walk($other_lots, static fn(PartLot $lot, int $key) => $lot->setUserBarcode($other_barcodes[$key]));

        //A part lot that still has active reservations for planned builds must not be removed via the
        //part edit form's collection widget, as that would silently break the reservation invariant.
        $blocked_by_reservations = false;
        if ($form->isSubmitted() && $form->isValid()) {
            //When merging, the other part gets deleted, so it must not have any active reservations either
            if ('merge' === $mode && ($merge_infos['other_part'] ?? null) instanceof Part && $merge_infos['other_part']->hasReservations()) {
                $blocked_by_reservations = true;
            }

            foreach ($partLotsBeforeSubmit as $lot) {
                if (!$new_part->getPartLots()->contains($lot) && !$lot->getReservations()->isEmpty()) {
                    $blocked_by_reservations = true;
                    break;
                }
            }
        }

        if ($blocked_by_reservations) {
            $this->addFlash('error', 'part_lot.delete.blocked_by_reservations');
        } elseif ($form->isSubmitted() && $form->isValid()) {
            //Upload passed files
            $attachments = $form['attachments'];
            foreach ($attachments as $attachment) {
                /** @var FormInterface $attachment */

                try {
                    $this->attachmentSubmitHandler->handleUpload($attachment->getData(), AttachmentUpload::fromAttachmentForm($attachment));
                } catch (AttachmentDownloadException $attachmentDownloadException) {
                    $this->addFlash(
                        'error',
                        $this->translator->trans('attachment.download_failed') . ' ' . $attachmentDownloadException->getMessage()
                    );

                    //An attachment, which has neither a file nor a URL (like one whose prepared file is not available
                    //anymore), would be an empty entry, so it is not saved
                    $failedAttachment = $attachment->getData();
                    if (!$failedAttachment->hasInternal() && !$failedAttachment->hasExternal()) {
                        $new_part->removeAttachment($failedAttachment);
                    }
                }
            }

            //Ensure that the master picture is still part of the attachments
            if ($new_part->getMasterPictureAttachment() !== null && !$new_part->getAttachments()->contains($new_part->getMasterPictureAttachment())) {
                $new_part->setMasterPictureAttachment(null);
            }

            $this->commentHelper->setMessage($form['log_comment']->getData());

            $this->em->persist($new_part);

            //When we are in merge mode, we have to remove the other part
            if ($mode === 'merge') {
                $this->em->wrapInTransaction(function () use ($other_part): void {
                    //Doctrine updates the merged part before it deletes the other one, so the unique values, which the
                    //merged part can take over, must be released first
                    $this->em->createQuery('UPDATE '.Part::class.' p SET p.ipn = NULL, p.built_project = NULL WHERE p = :part')
                        ->execute(['part' => $other_part]);
                    $this->em->remove($other_part);
                });
            } else {
                $this->em->flush();
            }
            if ($mode === 'new') {
                $this->addFlash('success', 'part.created_flash');
            } elseif ($mode === 'edit') {
                $this->addFlash('success', 'part.edited_flash');
            }

            $jobId = $request->query->get('jobId');
            //The button is null, if the form was submitted without the name of a button
            //@phpstan-ignore-next-line
            $clickedButton = $form->getClickedButton()?->getName();

            [$fallbackRoute, $fallbackParams] = match (true) {
                //Redirect to clone page if user wished that...
                'save_and_clone' === $clickedButton => ['part_clone', ['id' => $new_part->getID()]],
                'save_and_new' === $clickedButton => ['part_new', []],
                // Check if we're in bulk import mode and preserve jobId
                $jobId && isset($merge_infos['bulk_job']) => ['part_edit', ['id' => $new_part->getID(), 'jobId' => $jobId]],
                default => ['part_edit', ['id' => $new_part->getID()]],
            };

            //If a redirect URL was given, redirect there, otherwise to the page determined above
            return $this->safeRedirect($request->query->get('_redirect'), $fallbackRoute, $fallbackParams);
        }

        if ($form->isSubmitted() && !$form->isValid()) {
            $this->addFlash('error', 'part.created_flash.invalid');
        }

        $template = '';
        if ($mode === 'new') {
            $template = 'parts/edit/new_part.html.twig';
        } elseif ($mode === 'edit') {
            $template = 'parts/edit/edit_part_info.html.twig';
        } elseif ($mode === 'merge') {
            $template = 'parts/edit/merge_parts.html.twig';
        } elseif ($mode === 'update_from_ip') {
            $template = 'parts/edit/update_from_ip.html.twig';
        }

        $partRepository = $this->em->getRepository(Part::class);

        return $this->render(
            $template,
            [
                'part' => $new_part,
                'ipnSuggestions' => $partRepository->autoCompleteIpn($data, $data->getDescription(), $this->ipnSuggestSettings->suggestPartDigits),
                'form' => $form,
                'merge_old_name' => $merge_infos['tname_before'] ?? null,
                'merge_other' => $merge_infos['other_part'] ?? null,
                'bulk_job' => $merge_infos['bulk_job'] ?? null,
                'jobId' => $request->query->get('jobId')
            ]
        );
    }

    #[Route(path: '/{id}/stocktake', name: 'part_stocktake', methods: ['POST'])]
    #[IsCsrfTokenValid(new Expression("'part_stocktake-' ~ args['part'].getid()"), '_token')]
    public function stocktakeHandler(Part $part, EntityManagerInterface $em, PartLotWithdrawAddHelper $withdrawAddHelper,
        Request $request,
    ): Response
    {
        $partLot = $em->find(PartLot::class, $request->request->get('lot_id'));

        //Check that the user is allowed to stocktake the partlot
        $this->denyAccessUnlessGranted('stocktake', $partLot);

        if (!$partLot instanceof PartLot) {
            throw new \RuntimeException('Part lot not found!');
        }
        //Ensure that the partlot belongs to the part
        if ($partLot->getPart() !== $part) {
            throw new \RuntimeException("The origin partlot does not belong to the part!");
        }

        $actualAmount = (float) $request->request->get('actual_amount');
        $comment = $request->request->get('comment');

        $timestamp = null;
        $timestamp_str = $request->request->getString('timestamp', '');
        //Try to parse the timestamp
        if ($timestamp_str !== '') {
            $timestamp = new DateTime($timestamp_str);
        }

        //Ensure that the timestamp is not in the future
        if ($timestamp !== null && $timestamp > new DateTime("+20min")) {
            throw new \LogicException("The timestamp must not be in the future!");
        }

        //Like the other stock changes, with the lot locked and reloaded: otherwise the old amount in the log could be
        //outdated, or a concurrent change of the lot could be overwritten. The changes are saved to the DB by this.
        try {
            $withdrawAddHelper->withLockedLots([$partLot], static function () use ($withdrawAddHelper, $partLot, $part, $actualAmount, $comment, $timestamp): void {
                if ($partLot->getPart() !== $part) {
                    throw new StockConflictException('The part lot was moved to another part in the meantime!');
                }
                $withdrawAddHelper->stocktake($partLot, $actualAmount, $comment, $timestamp);
            });
        } catch (StockConflictException) {
            //The lot was deleted or moved in the meantime
            $this->addFlash('error', 'part.withdraw.stock_changed');

            return $this->safeRedirect($request->request->get('_redirect'), 'part_info', ['id' => $part->getID()]);
        }
        $this->addFlash('success', 'part.withdraw.success');

        //If a (local) redirect was passed, then redirect there, otherwise just redirect to the part page
        return $this->safeRedirect($request->request->get('_redirect'), 'part_info', ['id' => $part->getID()]);
    }

    #[Route(path: '/{id}/add_withdraw', name: 'part_add_withdraw', methods: ['POST'])]
    #[IsCsrfTokenValid(new Expression("'part_withraw' ~ args['part'].getID()"), '_csfr')]
    public function withdrawAddHandler(Part $part, Request $request, EntityManagerInterface $em, PartLotWithdrawAddHelper $withdrawAddHelper): Response
    {
        //Retrieve partlot from the request
        $partLot = $em->find(PartLot::class, $request->request->get('lot_id'));
        if (!$partLot instanceof PartLot) {
            throw new \RuntimeException('Part lot not found!');
        }
        //Ensure that the partlot belongs to the part
        if ($partLot->getPart() !== $part) {
            throw new \RuntimeException("The origin partlot does not belong to the part!");
        }

        //Try to determine the target lot (used for move actions), if the parameter is existing
        $targetId = $request->request->get('target_id', null);
        $targetLot = ($targetId && $targetId !== 'new') ? $em->find(PartLot::class, $targetId) : null;
        if ($targetLot && $targetLot->getPart() !== $part) {
            throw new \RuntimeException("The target partlot does not belong to the part!");
        }

        //The browser sends no target, if none of the lots can be selected
        if ($targetLot === null && $targetId !== 'new' && $request->request->get('action') === 'move') {
            $this->addFlash('warning', 'part.withdraw.no_target_lot');

            return $this->safeRedirect($request->request->get('_redirect'), 'part_info', ['id' => $part->getID()]);
        }

        //Extract the amount and comment from the request
        $amount = (float) $request->request->get('amount');
        $comment = $request->request->get('comment');
        $action = $request->request->get('action');
        $delete_lot_if_empty = $request->request->getBoolean('delete_lot_if_empty', false);

        $timestamp = null;
        $timestamp_str = $request->request->getString('timestamp', '');
        //Try to parse the timestamp
        if ($timestamp_str !== '') {
            $timestamp = new DateTime($timestamp_str);
        }

        //Ensure that the timestamp is not in the future
        if ($timestamp !== null && $timestamp > new DateTime("+20min")) {
            throw new \LogicException("The timestamp must not be in the future!");
        }

        //Ensure that the amount is not null or negative (also after rounding it for parts counted in whole pieces)
        if ($amount <= 0 || (!$part->useFloatAmount() && round($amount) <= 0)) {
            $this->addFlash('warning', 'part.withdraw.zero_amount');

            return $this->safeRedirect($request->request->get('_redirect'), 'part_info', ['id' => $part->getID()]);
        }

        //The stock change runs in a transaction, with the affected lots locked and reloaded: otherwise stock that is
        //reserved for a planned build at the same time could still be withdrawn or moved away.
        //Every action is locked, also adding: it writes the new absolute amount, so without the lock it could
        //overwrite a concurrent change of the same lot (e.g. a build adding its builds to it).
        //If an error is returned, nothing is saved.
        try {
            $error = $withdrawAddHelper->tryWithLockedLots(array_filter([$partLot, $targetLot]),
                function () use ($withdrawAddHelper, $em, $request, $part, $partLot, &$targetLot, $targetId, $action, $amount, $comment, $timestamp, $delete_lot_if_empty): string|TranslatableInterface|null {
                    //Stock that is reserved for planned builds can not be withdrawn or moved away
                    $amount_to_take = $part->useFloatAmount() ? $amount : round($amount);
                    if (in_array($action, ['withdraw', 'remove', 'move'], true) && $amount_to_take > $partLot->getWithdrawableAmount()) {
                        return 'part.withdraw.not_enough_available';
                    }

                    try {
                        switch ($action) {
                            case "withdraw":
                            case "remove":
                                $this->denyAccessUnlessGranted('withdraw', $partLot);
                                $withdrawAddHelper->withdraw($partLot, $amount, $comment, $timestamp, $delete_lot_if_empty);
                                break;
                            case "add":
                                $this->denyAccessUnlessGranted('add', $partLot);
                                $withdrawAddHelper->add($partLot, $amount, $comment, $timestamp);
                                break;
                            case "move":
                                $this->denyAccessUnlessGranted('move', $partLot);
                                if ($targetId === 'new') {
                                    $targetLot = new PartLot();
                                    $targetLot->setPart($part);
                                    $this->denyAccessUnlessGranted('create', $targetLot);

                                    $newLotForm = $this->createForm(PartLotType::class, $targetLot, [
                                        'measurement_unit' => $part->getPartUnit(),
                                        //CSRF is already covered by the outer withdraw/move form's token
                                        'csrf_protection' => false,
                                    ]);
                                    $newLotForm->handleRequest($request);
                                    if (!$newLotForm->isSubmitted() || !$newLotForm->isValid() || !$targetLot->getStorageLocation()) {
                                        return 'part.created_flash.invalid';
                                    }

                                    //The log entry of the move contains the ID of the lot, which is needed to undo it
                                    $em->persist($targetLot);
                                    $this->commentHelper->setMessage($comment);
                                    $em->flush();
                                } else {
                                    $this->denyAccessUnlessGranted('move', $targetLot);
                                }
                                $withdrawAddHelper->move($partLot, $targetLot, $amount, $comment, $timestamp, $delete_lot_if_empty);
                                break;
                            default:
                                throw new \RuntimeException("Unknown action!");
                        }
                    } catch (AccessDeniedException) {
                        return t('part.withdraw.access_denied');
                    }

                    return null;
                });
        } catch (StockConflictException) {
            //E.g. one of the lots was deleted, or its stock reserved, by a concurrent request
            $error = 'part.withdraw.stock_changed';
        }

        if ($error !== null) {
            $this->addFlash('error', $error);
        } else {
            $this->addFlash('success', 'part.withdraw.success');
        }

        //If a (local) redirect was passed, then redirect there, otherwise just redirect to the part page
        return $this->safeRedirect($request->request->get('_redirect'), 'part_info', ['id' => $part->getID()]);
    }
}
