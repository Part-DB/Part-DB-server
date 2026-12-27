<?php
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

declare(strict_types=1);

namespace App\Services\LogSystem;

use App\Entity\Attachments\Attachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\Parts\PartLot;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Exceptions\NoUndeleteDataException;
use App\Exceptions\StockConflictException;
use App\Exceptions\UndoNotPossibleException;
use App\Repository\LogEntryRepository;
use App\Services\ElementTypeNameGenerator;
use App\Services\EntitySystem\EntityConfigRegistry;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Undoes single log entries, or reverts elements to the state before a log entry, and shows what this would change.
 * Undoing the creation of an element is a normal deletion, and therefore not handled here.
 * @see \App\Tests\Controller\LogUndoPreviewTest
 */
final readonly class LogUndoHandler
{
    private LogEntryRepository $repo;

    public function __construct(
        private EntityManagerInterface $em,
        private TimeTravel $timeTravel,
        private StockMoveUndoHelper $stockMoveUndoHelper,
        private PartLotWithdrawAddHelper $withdrawAddHelper,
        private EntityConfigRegistry $entityConfigRegistry,
        private Security $security,
        private LogDataFormatter $dataFormatter,
        private ElementTypeNameGenerator $elementTypeNameGenerator,
    ) {
        $this->repo = $em->getRepository(AbstractLogEntry::class);
    }

    /**
     * Undoes or reverts the given log entry, and saves the changes. The caller has to check the permissions for the
     * target element.
     *
     * @throws UndoNotPossibleException|NoUndeleteDataException|StockConflictException
     */
    public function execute(AbstractLogEntry $entry, EventUndoMode $mode): RevertContext
    {
        $move = $this->findStockMove($entry, $mode);
        if ($move === null) {
            $context = $this->apply($entry, $mode, null);
            $this->timeTravel->flush($context);

            return $context;
        }

        $lots = $this->stockMoveUndoHelper->getChangedLots($move, !$entry instanceof ElementEditedLogEntry);

        return $this->withdrawAddHelper->withLockedLots($lots, function () use ($entry, $mode, $move): RevertContext {
            $context = $this->apply($entry, $mode, $move);
            $this->timeTravel->flush($context);

            return $context;
        });
    }

    /**
     * Determines what execute() would change, without saving anything. The entity manager is cleared afterward, so that
     * the changes can not be saved accidentally.
     *
     * @throws UndoNotPossibleException|NoUndeleteDataException|StockConflictException
     */
    public function preview(AbstractLogEntry $entry, EventUndoMode $mode): UndoPreview
    {
        try {
            $move = $this->findStockMove($entry, $mode);
            $context = $this->apply($entry, $mode, $move);

            //The stock of a move is changed relative to the current stock, so nothing gets overwritten
            $conflicts = $mode === EventUndoMode::UNDO && $entry instanceof ElementEditedLogEntry
                ? array_diff($this->repo->getFieldsChangedAfter($entry), $move === null ? [] : ['amount']) : [];

            return new UndoPreview(
                changed: $this->getChanges($entry, $context, $conflicts),
                undeleted: array_map($this->formatLabel(...), $context->getAllUndeleted()),
                removed: array_map($this->formatLabel(...), $context->getRemoved()),
                incomplete: $context->isIncomplete(),
                stockKept: $context->isStockKept(),
                elementsSkipped: $context->areElementsSkipped(),
            );
        } finally {
            $this->em->clear();
        }
    }

    /**
     * Applies the changes to the elements, without saving them.
     */
    private function apply(AbstractLogEntry $entry, EventUndoMode $mode, ?PartStockChangedLogEntry $move): RevertContext
    {
        if ($mode === EventUndoMode::REVERT) {
            return $this->applyRevert($entry);
        }

        if ($entry instanceof ElementEditedLogEntry) {
            $element = $this->em->find($entry->getTargetClass(), $entry->getTargetID());
            if (!$element instanceof AbstractDBElement) {
                throw new UndoNotPossibleException('log.undo.do_undelete_before');
            }

            return $move !== null && $element instanceof PartLot
                ? $this->stockMoveUndoHelper->undoEdit($element, $entry, $move)
                : $this->timeTravel->undoEdit($element, $entry);
        }

        if ($entry instanceof ElementDeletedLogEntry || $entry instanceof CollectionElementDeleted) {
            [$class, $id] = $this->getDeletedElement($entry);
            if ($this->em->find($class, $id) !== null) {
                throw new UndoNotPossibleException('log.undo.element_element_already_undeleted');
            }

            return $move !== null ? $this->stockMoveUndoHelper->undoDeletion($move) : $this->timeTravel->undeleteWithChildren($class, $id);
        }

        throw new UndoNotPossibleException('log.undo.log_type_invalid');
    }

    private function applyRevert(AbstractLogEntry $entry): RevertContext
    {
        $timestamp = $entry->getTimestamp();
        //Reverting restores the state before the timestamp. For a creation we want the state directly after it, otherwise
        //the element itself, and everything created together with it (e.g. the lots of a part) would be removed
        if ($entry instanceof ElementCreatedLogEntry) {
            $timestamp = min($timestamp->modify('+1 second'), new \DateTimeImmutable());
        }

        $class = $entry->getTargetClass();
        $id = $entry->getTargetID();
        $element = $this->em->find($class, $id);
        $old_amount = $element instanceof PartLot ? $element->getAmount() : 0.0;

        if ($element instanceof AbstractDBElement) {
            $context = $this->timeTravel->revertEntityToTimestamp($element, $timestamp, $this->mayRevertAssociated(...));
        } else { //If the element is not available in DB try to undelete it
            $context = $this->timeTravel->undeleteAndRevertToTimestamp($class, $id, $timestamp, $this->mayRevertAssociated(...));
            $element = $context->getUndeleted($class, $id);
        }

        //The other lots of the part are not reverted together with a lot. If stock was moved between them, reverting only
        //this one would create or destroy stock
        if ($element instanceof PartLot && $element->getAmount() !== $old_amount && $this->repo->wasStockMovedSince($element, $timestamp)) {
            $element->setAmount($old_amount);
            $context->markStockKept();
        }

        return $context;
    }

    /**
     * Returns the stock move that has to be undone to undo the given entry, or null if it was not caused by a move.
     */
    private function findStockMove(AbstractLogEntry $entry, EventUndoMode $mode): ?PartStockChangedLogEntry
    {
        if ($mode !== EventUndoMode::UNDO) {
            return null;
        }

        if ($entry instanceof ElementEditedLogEntry) {
            $lot = $entry->getTargetClass() === PartLot::class ? $this->em->find(PartLot::class, $entry->getTargetID()) : null;

            return $lot === null ? null : $this->stockMoveUndoHelper->findMoveOfEdit($lot, $entry);
        }

        if ($entry instanceof ElementDeletedLogEntry || $entry instanceof CollectionElementDeleted) {
            [$class, $id] = $this->getDeletedElement($entry);

            return $class === PartLot::class && $this->em->find($class, $id) === null
                ? $this->stockMoveUndoHelper->findMoveOfDeletion($id, $entry) : null;
        }

        return null;
    }

    /**
     * @return array{class-string<AbstractDBElement>, int}
     */
    private function getDeletedElement(ElementDeletedLogEntry|CollectionElementDeleted $entry): array
    {
        return $entry instanceof CollectionElementDeleted
            ? [$entry->getDeletedElementClass($this->entityConfigRegistry), $entry->getDeletedElementID()]
            : [$entry->getTargetClass(), $entry->getTargetID()];
    }

    /**
     * Checks if the current user may revert an element, which belongs to the element being reverted.
     */
    private function mayRevertAssociated(AbstractDBElement $element): bool
    {
        //The voters of attachments and BOM entries do not know the revert operation, so their owner is decisive
        if ($element instanceof Attachment) {
            $owner = $element->getElement();
            return $owner !== null && $this->security->isGranted('revert_element', $owner);
        }
        if ($element instanceof ProjectBOMEntry) {
            return $this->security->isGranted('revert_element', $element->getProject() ?? Project::class);
        }

        return $this->security->isGranted('revert_element', $element);
    }

    /**
     * @param  string[]  $conflicts The fields of the target element, that were changed again after the entry
     * @return list<array{label: string, changes: list<array{field: string, before: string, after: string, conflict: bool}>}>
     */
    private function getChanges(AbstractLogEntry $entry, RevertContext $context, array $conflicts): array
    {
        $uow = $this->em->getUnitOfWork();
        $uow->computeChangeSets();

        $new = [...$context->getAllUndeleted(), ...$context->getRemoved()];
        $result = [];
        foreach ($uow->getIdentityMap() as $elements) {
            foreach ($elements as $element) {
                if (!$element instanceof AbstractDBElement || $element instanceof AbstractLogEntry || in_array($element, $new, true)
                    || $this->em->isUninitializedObject($element)) {
                    continue;
                }

                $is_target = $element->getID() === $entry->getTargetID() && is_a($element, (string) $entry->getTargetClass());
                $changes = [];
                foreach ([...$uow->getEntityChangeSet($element), ...$this->getNameListChanges($element)] as $field => $change) {
                    //Changed collections are not relevant, as the undeleted and removed elements are listed separately
                    if ($field === 'lastModified' || !is_array($change)) {
                        continue;
                    }
                    $before = $this->formatValue($change[0], $entry, $field);
                    $after = $this->formatValue($change[1], $entry, $field);
                    if ($before !== $after) {
                        $changes[] = ['field' => $field, 'before' => $before, 'after' => $after,
                            'conflict' => $is_target && in_array($field, $conflicts, true)];
                    }
                }

                if ($changes !== []) {
                    $result[] = ['label' => $this->formatLabel($element), 'changes' => $changes];
                }
            }
        }

        return $result;
    }

    /**
     * Tags and alternative names are elements of their own, but are logged like a field containing their names.
     * @return array<string, array{string, string}>
     */
    private function getNameListChanges(AbstractDBElement $element): array
    {
        $result = [];
        $metadata = $this->em->getClassMetadata($element::class);
        foreach (['tagEntities' => 'tags', 'alternative_names' => 'alternative_names'] as $association => $field) {
            $collection = $metadata->hasAssociation($association) ? $metadata->getFieldValue($element, $association) : null;
            if ($collection instanceof PersistentCollection && $collection->isDirty()) {
                $names = static function (array $elements): string {
                    $names = array_map(static fn(object $e): string => (string) $e->getName(), $elements);
                    natcasesort($names);
                    return implode(', ', $names);
                };
                $result[$field] = [$names($collection->getSnapshot()), $names($collection->toArray())];
            }
        }

        return $result;
    }

    private function formatValue(mixed $value, AbstractLogEntry $entry, string $field): string
    {
        if ($value instanceof AbstractDBElement) {
            return $this->formatLabel($value);
        }
        if ($value instanceof BigDecimal) {
            $value = (string) $value->strippedOfTrailingZeros();
        } elseif ($value instanceof \BackedEnum) {
            $value = $value->value;
        } elseif (is_object($value)) {
            //Bring it to the same form, as it is saved in the log
            $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }

        return $this->dataFormatter->formatData($value, $entry, $field);
    }

    private function formatLabel(AbstractDBElement $element): string
    {
        return $this->elementTypeNameGenerator->formatLabelHTMLForEntity($element);
    }
}
