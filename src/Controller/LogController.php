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
use App\Entity\Attachments\Attachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Exceptions\ActiveReservationsException;
use App\Exceptions\NoUndeleteDataException;
use App\Exceptions\StockConflictException;
use App\Form\Filters\LogFilterType;
use App\Services\EntitySystem\EntityConfigRegistry;
use App\Services\LogSystem\EventUndoHelper;
use App\Services\LogSystem\EventUndoMode;
use App\Services\LogSystem\LogEntryExtraFormatter;
use App\Services\LogSystem\LogLevelHelper;
use App\Services\LogSystem\LogTargetHelper;
use App\Services\LogSystem\RevertContext;
use App\Services\LogSystem\StockMoveUndoHelper;
use App\Services\LogSystem\TimeTravel;
use App\Services\AdminPages\AdminDeleteHelper;
use App\Settings\BehaviorSettings\TableSettings;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use InvalidArgumentException;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[Route(path: '/log')]
class LogController extends AbstractController
{
    use SafeRedirectTrait;

    public function __construct(
        protected EntityManagerInterface $entityManager,
        protected TimeTravel $timeTravel,
        private readonly EntityConfigRegistry $entityConfigRegistry,
        private readonly AdminDeleteHelper $deleteHelper,
        private readonly StockMoveUndoHelper $stockMoveUndoHelper,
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
        ]);
    }

    #[Route(path: '/{id}/delete', name: 'log_delete', methods: ['DELETE'])]
    public function deleteLogEntry(Request $request, AbstractLogEntry $logEntry, EntityManagerInterface $entityManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('delete', $logEntry);

        if ($this->isCsrfTokenValid('delete'.$logEntry->getID(), $request->request->get('_token'))) {
            //Remove part
            $entityManager->remove($logEntry);
            //Flush changes
            $entityManager->flush();
            $this->addFlash('success', 'log.delete.success');
        }

        return $this->redirectToRoute('homepage');
    }


    #[Route(path: '/undo', name: 'log_undo', methods: ['POST'])]
    #[IsCsrfTokenValid('log_undo', '_token')]
    public function undoRevertLog(Request $request, EventUndoHelper $eventUndoHelper): RedirectResponse
    {
        $mode = EventUndoMode::UNDO;
        $id = $request->request->getInt('undo');

        //If no undo value was set check if a revert was set
        if (0 === $id) {
            $id = $request->request->getInt('revert');
            $mode = EventUndoMode::REVERT;
        }

        if (0 === $id) {
            throw new InvalidArgumentException('No log entry ID was given!');
        }

        $log_element = $this->entityManager->find(AbstractLogEntry::class, $id);
        if (!$log_element instanceof AbstractLogEntry) {
            throw new InvalidArgumentException('No log entry with the given ID is existing!');
        }

        $this->denyAccessUnlessGranted('revert_element', $log_element->getTargetClass());

        $eventUndoHelper->setMode($mode);
        $eventUndoHelper->setUndoneEvent($log_element);

        try {
            if (EventUndoMode::UNDO === $mode) {
                $this->undoLog($log_element);
            } else {
                $this->revertLog($log_element);
            }
        } catch (StockConflictException) {
            //The edit was caused by a stock move, but the stock can not be moved back (e.g. it was already used)
            $this->addFlash('error', 'log.undo.stock_move_not_possible');
        } catch (ActiveReservationsException) {
            //E.g. it would delete a part lot, or move a BOM entry to another part, that stock is reserved for. Nothing
            //was saved then.
            $this->addFlash('error', 'log.undo.blocked_by_reservations');
        } catch (NoUndeleteDataException|EntityNotFoundException|ConstraintViolationException) {
            //E.g. the log does not contain the data of a deleted element, or the old category of a part was deleted
            $this->addFlash('error', 'log.undo.missing_data');
        } finally {
            $eventUndoHelper->clearUndoneEvent();
        }

        return $this->safeRedirect($request->request->get('redirect_back'), 'log_view');
    }

    protected function revertLog(AbstractLogEntry $logEntry): void
    {
        $timestamp = $logEntry->getTimestamp();
        //Reverting restores the state before the timestamp. For a creation we want the state directly after it, otherwise
        //the element itself, and everything created together with it (e.g. the lots of a part) would be removed
        if ($logEntry instanceof ElementCreatedLogEntry) {
            $timestamp = min($timestamp->modify('+1 second'), new \DateTimeImmutable());
        }
        $element = $this->entityManager->find($logEntry->getTargetClass(), $logEntry->getTargetID());
        if ($element instanceof AbstractDBElement) {
            $context = $this->timeTravel->revertEntityToTimestamp($element, $timestamp, $this->mayRevertAssociated(...));
        } else { //If the element is not available in DB try to undelete it
            $context = $this->timeTravel->undeleteAndRevertToTimestamp($logEntry->getTargetClass(), $logEntry->getTargetID(),
                $timestamp, $this->mayRevertAssociated(...));
        }

        $this->timeTravel->flush($context);
        $this->addFlash('success', 'log.undo.revert_success');
        $this->warnIfIncomplete($context);
    }

    /**
     * Informs the user, if some texts could not be restored, because the log only contains a shortened version of them.
     */
    private function warnIfIncomplete(RevertContext $context): void
    {
        if ($context->isIncomplete()) {
            $this->addFlash('warning', 'log.undo.shortened_data');
        }
    }

    /**
     * Checks if the current user may revert an element, which is associated with the element being reverted.
     */
    private function mayRevertAssociated(AbstractDBElement $element): bool
    {
        //The voters of attachments and BOM entries do not know the revert operation, so their owner is decisive
        if ($element instanceof Attachment) {
            $owner = $element->getElement();
            return $owner !== null && $this->isGranted('revert_element', $owner);
        }
        if ($element instanceof ProjectBOMEntry) {
            return $this->isGranted('revert_element', $element->getProject() ?? Project::class);
        }

        return $this->isGranted('revert_element', $element);
    }

    protected function undoLog(AbstractLogEntry $log_element): void
    {
        if ($log_element instanceof ElementDeletedLogEntry || $log_element instanceof CollectionElementDeleted) {
            if ($log_element instanceof ElementDeletedLogEntry) {
                $element_class = $log_element->getTargetClass();
                $element_id = $log_element->getTargetID();
            } else {
                $element_class = $log_element->getDeletedElementClass($this->entityConfigRegistry);
                $element_id = $log_element->getDeletedElementID();
            }

            //Check if the element we want to undelete already exits
            if (null === $this->entityManager->find($element_class, $element_id)) {
                $move = $element_class === PartLot::class ? $this->stockMoveUndoHelper->findMoveOfDeletion($element_id, $log_element) : null;
                if ($move !== null) {
                    $context = $this->stockMoveUndoHelper->undoDeletion($move);
                } else {
                    $context = $this->timeTravel->undeleteWithChildren($element_class, $element_id);
                    $this->timeTravel->flush($context);
                }
                $this->addFlash('success', 'log.undo.element_undelete_success');
                $this->warnIfIncomplete($context);
            } else {
                $this->addFlash('warning', 'log.undo.element_element_already_undeleted');
            }
        } elseif ($log_element instanceof ElementCreatedLogEntry) {
            $element = $this->entityManager->find($log_element->getTargetClass(), $log_element->getTargetID());
            if (null !== $element) {
                //Undoing the creation deletes the element, so the same rules as for a normal deletion apply
                $this->denyAccessUnlessGranted('delete', $element);
                if (!$this->deleteHelper->checkDelete($element)) {
                    return;
                }

                $this->deleteHelper->remove($element);
                $this->entityManager->flush();
                $this->addFlash('success', 'log.undo.element_delete_success');
            } else {
                $this->addFlash('warning', 'log.undo.element.element_already_delted');
            }
        } elseif ($log_element instanceof ElementEditedLogEntry) {
            $element = $this->entityManager->find($log_element->getTargetClass(), $log_element->getTargetID());
            if ($element instanceof AbstractDBElement) {
                $move = $element instanceof PartLot ? $this->stockMoveUndoHelper->findMoveOfEdit($element, $log_element) : null;
                if ($move !== null) {
                    $context = $this->stockMoveUndoHelper->undoEdit($element, $log_element, $move);
                } else {
                    $context = $this->timeTravel->undoEdit($element, $log_element);
                    $this->timeTravel->flush($context);
                }
                $this->addFlash('success', 'log.undo.element_change_undone');
                $this->warnIfIncomplete($context);
            } else {
                $this->addFlash('error', 'log.undo.do_undelete_before');
            }
        } else {
            $this->addFlash('error', 'log.undo.log_type_invalid');
        }
    }
}
