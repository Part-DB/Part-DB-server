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

use App\DataTables\Filters\LogFilter;
use App\Controller\Helpers\SafeRedirectTrait;
use App\DataTables\LogDataTable;
use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Exceptions\ActiveReservationsException;
use App\Exceptions\NoUndeleteDataException;
use App\Exceptions\StockConflictException;
use App\Exceptions\UndoNotPossibleException;
use App\Form\Filters\LogFilterType;
use App\Services\LogSystem\EventUndoHelper;
use App\Services\LogSystem\EventUndoMode;
use App\Services\LogSystem\LogEntryExtraFormatter;
use App\Services\LogSystem\LogLevelHelper;
use App\Services\LogSystem\LogTargetHelper;
use App\Services\LogSystem\LogUndoHandler;
use App\Services\LogSystem\RequestUndoHandler;
use App\Services\LogSystem\UndoPermissionChecker;
use App\Services\LogSystem\UndoPreview;
use App\Services\ElementTypeNameGenerator;
use App\Services\AdminPages\AdminDeleteHelper;
use App\Settings\BehaviorSettings\TableSettings;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\Exception\EntityMissingAssignedId;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[Route(path: '/log')]
class LogController extends AbstractController
{
    use SafeRedirectTrait;

    public function __construct(
        protected EntityManagerInterface $entityManager,
        private readonly AdminDeleteHelper $deleteHelper,
        private readonly ElementTypeNameGenerator $elementTypeNameGenerator,
        private readonly UndoPermissionChecker $undoPermissionChecker,
    ) {
    }

    #[Route(path: '/', name: 'log_view')]
    public function showLogs(Request $request, DataTableFactory $dataTable, TableSettings $tableSettings): Response
    {
        $this->denyAccessUnlessGranted('@system.show_logs');

        $formRequest = clone $request;
        $formRequest->setMethod('GET');
        $filter = new LogFilter();

        $filterForm = $this->createForm(LogFilterType::class, $filter, ['method' => 'GET']);

        $filterForm->handleRequest($formRequest);

        $table = $dataTable->createFromType(LogDataTable::class, [
            'filter' => $filter,
        ], ['pageLength' => $tableSettings->fullDefaultPageSize])
            ->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('log_system/log_list.html.twig', [
            'datatable' => $table,
            'filterForm' => $filterForm,
        ]);
    }

    #[Route(path: '/{id}/details', name: 'log_details')]
    public function logDetails(AbstractLogEntry $logEntry, LogEntryExtraFormatter $logEntryExtraFormatter,
        LogLevelHelper $logLevelHelper, LogTargetHelper $logTargetHelper, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('show_details', $logEntry);

        $extra_html = $logEntryExtraFormatter->format($logEntry);
        $target_html = $logTargetHelper->formatTarget($logEntry);

        $repo = $entityManager->getRepository(AbstractLogEntry::class);
        $target_element = $repo->getTargetElement($logEntry);

        return $this->render('log_system/details/log_details.html.twig', [
            'log_entry' => $logEntry,
            'target_element' => $target_element,
            'extra_html' => $extra_html,
            'target_html' => $target_html,
            'log_level_helper' => $logLevelHelper,
            'can_undo_request' => RequestUndoHandler::supports($logEntry),
        ]);
    }

    #[Route(path: '/{id}/delete', name: 'log_delete', methods: ['DELETE'])]
    #[IsCsrfTokenValid(new Expression("'delete' ~ args['logEntry'].getID()"), '_token')]
    public function deleteLogEntry(AbstractLogEntry $logEntry, EntityManagerInterface $entityManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('delete', $logEntry);

        //Remove part
        $entityManager->remove($logEntry);
        //Flush changes
        $entityManager->flush();
        $this->addFlash('success', 'log.delete.success');

        return $this->redirectToRoute('homepage');
    }


    /**
     * Shows what undoing or reverting a log entry would change, and lets the user confirm it.
     */
    #[Route(path: '/undo', name: 'log_undo_preview', methods: ['GET'])]
    public function previewUndoRevertLog(Request $request, LogUndoHandler $undoHandler): Response
    {
        [$id, $mode] = $this->getUndoneEntry($request->query);
        $redirect_back = $request->query->get('redirect_back');
        $log_element = $this->findUndoneEntry($id, $mode);

        $preview = $this->runUndo(function () use ($log_element, $mode, $undoHandler): UndoPreview {
            $element = $this->findElementToDelete($log_element, $mode);

            return $element === null
                ? $undoHandler->preview($log_element, $mode)
                : new UndoPreview(removed: [$this->elementTypeNameGenerator->formatLabelHTMLForEntity($element)]);
        });

        if ($preview === null) {
            return $this->safeRedirect($redirect_back, 'log_view');
        }

        return $this->render('log_system/undo_preview.html.twig', [
            //The entity manager was cleared by the preview
            'log_entry' => $this->findUndoneEntry($id, $mode),
            'mode' => $mode,
            'preview' => $preview,
            'redirect_back' => static::sanitizeRedirectTarget($redirect_back) ?? $this->generateUrl('log_view'),
        ]);
    }

    #[Route(path: '/undo', name: 'log_undo', methods: ['POST'])]
    #[IsCsrfTokenValid('log_undo', '_token')]
    public function undoRevertLog(Request $request, EventUndoHelper $eventUndoHelper, LogUndoHandler $undoHandler): RedirectResponse
    {
        [$id, $mode] = $this->getUndoneEntry($request->request);
        $log_element = $this->findUndoneEntry($id, $mode);

        $hash = $request->request->getString('hash');
        try {
            $confirmed = $this->runUndo(function () use ($id, $log_element, $mode, $undoHandler, $eventUndoHelper, $hash): bool {
                $eventUndoHelper->setMode($mode);
                $eventUndoHelper->setUndoneEvent($log_element);

                $element = $this->findElementToDelete($log_element, $mode);
                if ($element !== null) {
                    //Only do what the user has confirmed
                    if (!hash_equals((new UndoPreview(removed: [$this->elementTypeNameGenerator->formatLabelHTMLForEntity($element)]))->getHash(), $hash)) {
                        return false;
                    }
                    $this->deleteHelper->remove($element);
                    $this->entityManager->flush();
                    $this->addFlash('success', 'log.undo.element_delete_success');

                    return true;
                }

                $preview = $undoHandler->preview($log_element, $mode);
                $this->denyInvalidUndo($preview);
                //The element could have been changed since the preview was shown, so the user has not seen what would be overwritten
                if (!hash_equals($preview->getHash(), $hash)) {
                    return false;
                }
                //The entity manager was cleared by the preview
                $log_element = $this->findUndoneEntry($id, $mode);
                $eventUndoHelper->setUndoneEvent($log_element);

                $context = $undoHandler->execute($log_element, $mode);
                $this->addFlash('success', match (true) {
                    $mode === EventUndoMode::REVERT => 'log.undo.revert_success',
                    $log_element instanceof ElementEditedLogEntry => 'log.undo.element_change_undone',
                    default => 'log.undo.element_undelete_success',
                });
                //Some texts could not be restored, because the log only contains a shortened version of them
                if ($context->isIncomplete()) {
                    $this->addFlash('warning', 'log.undo.shortened_data');
                }
                if ($context->isStockKept()) {
                    $this->addFlash('warning', 'log.undo.stock_kept');
                }
                if ($context->areFilesKept()) {
                    $this->addFlash('warning', 'log.undo.file_kept');
                }
                if ($context->areElementsSkipped()) {
                    $this->addFlash('warning', 'log.undo.elements_skipped');
                }

                return true;
            });
        } finally {
            $eventUndoHelper->clearUndoneEvent();
        }

        if ($confirmed === false) {
            $this->addFlash('warning', 'log.undo.request.preview_outdated');

            return $this->redirectToRoute('log_undo_preview', [$mode->value => $id, 'redirect_back' => $request->request->get('redirect_back')]);
        }

        return $this->safeRedirect($request->request->get('redirect_back'), 'log_view');
    }

    /**
     * Shows what undoing all changes of the request, that created the log entry, would change.
     */
    #[Route(path: '/undo_request', name: 'log_undo_request_preview', methods: ['GET'])]
    public function previewUndoRequest(Request $request, RequestUndoHandler $undoHandler): Response
    {
        $id = $request->query->getInt('entry');
        $redirect_back = $request->query->get('redirect_back');
        $log_element = $this->findUndoneRequestEntry($id);

        $preview = $this->runUndo(static fn(): UndoPreview => $undoHandler->preview($log_element));
        if ($preview === null) {
            return $this->safeRedirect($redirect_back, 'log_view');
        }

        return $this->render('log_system/undo_request_preview.html.twig', [
            //The entity manager was cleared by the preview
            'log_entry' => $this->findUndoneRequestEntry($id),
            'mode' => EventUndoMode::UNDO,
            'preview' => $preview,
            'redirect_back' => static::sanitizeRedirectTarget($redirect_back) ?? $this->generateUrl('log_view'),
        ]);
    }

    #[Route(path: '/undo_request', name: 'log_undo_request', methods: ['POST'])]
    #[IsCsrfTokenValid('log_undo', '_token')]
    public function undoRequest(Request $request, RequestUndoHandler $undoHandler): RedirectResponse
    {
        $id = $request->request->getInt('entry');
        $redirect_back = $request->request->get('redirect_back');
        $log_element = $this->findUndoneRequestEntry($id);

        $unchanged = $this->runUndo(function () use ($id, $log_element, $request, $undoHandler): bool {
            //Only do what the user has confirmed
            $preview = $undoHandler->preview($log_element);
            if (!hash_equals($preview->getHash(), $request->request->getString('hash'))) {
                return false;
            }
            $this->denyInvalidUndo($preview);
            //The entity manager was cleared by the preview
            $undoHandler->execute($this->findUndoneRequestEntry($id));

            return true;
        });

        if ($unchanged === false) {
            $this->addFlash('warning', 'log.undo.request.preview_outdated');

            return $this->redirectToRoute('log_undo_request_preview', ['entry' => $id, 'redirect_back' => $redirect_back]);
        }
        if ($unchanged === true) {
            $this->addFlash('success', 'log.undo.request.success');
        }

        return $this->safeRedirect($redirect_back, 'log_view');
    }

    /**
     * Returns the log entry with the given ID, if the user is allowed to undo its request. The permissions for the other
     * changes of the request are checked by the RequestUndoHandler.
     */
    private function findUndoneRequestEntry(int $id): AbstractLogEntry
    {
        $entry = $this->entityManager->find(AbstractLogEntry::class, $id)
            ?? throw $this->createNotFoundException('No log entry with the given ID is existing!');
        $this->denyAccessUnlessGranted('show_details', $entry);

        return $entry;
    }

    /**
     * Reads the ID of the log entry and the mode from the submitted undo or revert button.
     * @param  InputBag<string>  $input
     * @return array{int, EventUndoMode}
     */
    private function getUndoneEntry(InputBag $input): array
    {
        $id = $input->getInt('undo');
        if (0 !== $id) {
            return [$id, EventUndoMode::UNDO];
        }

        //If no undo value was set check if a revert was set
        $id = $input->getInt('revert');
        if (0 === $id) {
            throw new BadRequestHttpException('No log entry ID was given!');
        }

        return [$id, EventUndoMode::REVERT];
    }

    /**
     * Returns the log entry with the given ID, if the user is allowed to undo it.
     */
    private function findUndoneEntry(int $id, EventUndoMode $mode): AbstractLogEntry
    {
        $log_element = $this->entityManager->find(AbstractLogEntry::class, $id);
        if (!$log_element instanceof AbstractLogEntry) {
            throw $this->createNotFoundException('No log entry with the given ID is existing!');
        }

        if (!$this->undoPermissionChecker->canUndo($log_element, $mode)) {
            throw $this->createAccessDeniedException();
        }

        return $log_element;
    }

    /**
     * Undoing the creation of an element deletes it, so the same rules as for a normal deletion apply.
     * @return AbstractDBElement|null The element to delete, or null if the log entry does not have to be undone this way
     */
    private function findElementToDelete(AbstractLogEntry $log_element, EventUndoMode $mode): ?AbstractDBElement
    {
        if ($mode !== EventUndoMode::UNDO || !$log_element instanceof ElementCreatedLogEntry) {
            return null;
        }

        $element = $this->entityManager->find($log_element->getTargetClass(), $log_element->getTargetID());
        if (!$element instanceof AbstractDBElement) {
            throw new UndoNotPossibleException('log.undo.element.element_already_delted');
        }

        $this->denyAccessUnlessGranted('delete', $element);
        //This already informs the user about the reason
        if (!$this->deleteHelper->checkDelete($element)) {
            throw new UndoNotPossibleException();
        }

        return $element;
    }

    /**
     * @throws UndoNotPossibleException If the elements would have a state afterward, that is not allowed
     */
    private function denyInvalidUndo(UndoPreview $preview): void
    {
        if ($preview->hasErrors()) {
            throw new UndoNotPossibleException('log.undo.invalid_state');
        }
    }

    /**
     * Runs the operation, and informs the user if the log entry can not be undone.
     * @template T
     * @param  callable(): T  $operation
     * @return T|null Null if the log entry can not be undone. Nothing was saved then.
     */
    private function runUndo(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (UndoNotPossibleException $e) {
            if ($e->getMessage() !== '') {
                $this->addFlash('warning', $e->getMessage());
            }
        } catch (StockConflictException) {
            //The edit was caused by a stock move, but the stock can not be moved back (e.g. it was already used)
            $this->addFlash('error', 'log.undo.stock_move_not_possible');
        } catch (ActiveReservationsException) {
            //E.g. it would delete a part lot, or move a BOM entry to another part, that stock is reserved for.
            $this->addFlash('error', 'log.undo.blocked_by_reservations');
        } catch (NoUndeleteDataException|EntityNotFoundException|ConstraintViolationException|EntityMissingAssignedId) {
            //E.g. the log does not contain the data of a deleted element, or the old category of a part was deleted
            $this->addFlash('error', 'log.undo.missing_data');
        }

        return null;
    }
}
