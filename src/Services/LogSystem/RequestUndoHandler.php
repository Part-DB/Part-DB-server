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
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\LogSystem\PartStockChangeType;
use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Tag;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Exceptions\StockConflictException;
use App\Exceptions\UndoNotPossibleException;
use App\Repository\LogEntryRepository;
use App\Services\ElementTypeNameGenerator;
use App\Services\EntitySystem\EntityConfigRegistry;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Services\UserSystem\CurrentUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Undoes all changes that were made by a request (e.g. a bulk action or an import) together. Changes that would affect
 * newer ones are skipped, as nobody can check them individually for many elements.
 * @see \App\Tests\Controller\LogUndoRequestTest
 */
final readonly class RequestUndoHandler
{
    /** The maximum number of created, edited and deleted elements, that can be undone at once */
    public const MAX_CHANGES = 500;

    /** These only contain the progress of an import, which is not part of the changed data */
    private const IGNORED_TYPES = [LogTargetType::BULK_INFO_PROVIDER_IMPORT_JOB, LogTargetType::BULK_INFO_PROVIDER_IMPORT_JOB_PART];

    /** Undoing these would allow to build a project (and take its parts from the stock) twice */
    private const FORBIDDEN_TYPES = [LogTargetType::PLANNED_BUILD, LogTargetType::PART_LOT_RESERVATION];

    private LogEntryRepository $repo;

    public function __construct(
        private EntityManagerInterface $em,
        private TimeTravel $timeTravel,
        private PartLotWithdrawAddHelper $withdrawAddHelper,
        private EntityConfigRegistry $entityConfigRegistry,
        private ElementUsageFinder $usageFinder,
        private UndoChangeCollector $changeCollector,
        private ElementTypeNameGenerator $elementTypeNameGenerator,
        private EventUndoHelper $eventUndoHelper,
        private Security $security,
        private UndoValidator $undoValidator,
        private CurrentUserProvider $currentUserProvider,
    ) {
        $this->repo = $em->getRepository(AbstractLogEntry::class);
    }

    /**
     * Checks if the request that created the entry can be undone at all.
     */
    public static function supports(AbstractLogEntry $entry): bool
    {
        //A console command uses the same ID for everything it does, which can be many independent operations
        return $entry->getRequestId() !== null && $entry->getAccessMethod() !== AccessMethod::CLI
            && ($entry instanceof ElementCreatedLogEntry || $entry instanceof ElementEditedLogEntry
                || $entry instanceof ElementDeletedLogEntry || $entry instanceof CollectionElementDeleted
                || $entry instanceof PartStockChangedLogEntry);
    }

    /**
     * Determines what execute() would change, without saving anything. The entity manager is cleared afterward, so that
     * the changes can not be saved accidentally.
     *
     * @param  AbstractLogEntry  $entry Any entry of the request
     * @throws UndoNotPossibleException
     */
    public function preview(AbstractLogEntry $entry): UndoPreview
    {
        try {
            $could_edit_permissions = $this->undoValidator->canCurrentUserEditPermissions();
            [$context, $skipped] = $this->apply($entry, $this->loadEntries($entry));
            $violations = $this->undoValidator->validate($context, $could_edit_permissions);
            //Doctrine can not handle new tags anymore, while the IDs of the undeleted ones are assigned
            array_map($this->em->persist(...), $this->findNewTags($context));

            return $this->timeTravel->withPersistedElements($context, fn(): UndoPreview => new UndoPreview(
                changed: $this->changeCollector->getChanges($entry, $context, []),
                undeleted: array_map($this->formatLabel(...), $context->getAllUndeleted()),
                removed: array_map($this->formatLabel(...), $context->getRemoved()),
                incomplete: $context->isIncomplete(),
                skipped: $skipped,
                violations: $violations,
            ));
        } finally {
            $this->em->clear();
            $this->currentUserProvider->reloadLoggedInUser();
        }
    }

    /**
     * Undoes all changes of the request that created the given entry, and saves them. The caller has to check, that the
     * preview does not contain errors.
     *
     * @throws UndoNotPossibleException
     */
    public function execute(AbstractLogEntry $entry): void
    {
        $entries = $this->loadEntries($entry);
        $lots = [];
        foreach ($entries as $log) {
            $ids = match (true) {
                $log instanceof PartStockChangedLogEntry => [$log->getTargetID(), $log->getMoveToTargetID()],
                //The new stock is compared with the reservations
                $log instanceof ElementEditedLogEntry && $log->getTargetClass() === PartLot::class => [$log->getTargetID()],
                default => [],
            };
            foreach ($ids as $id) {
                $lot = $id === null ? null : $this->em->find(PartLot::class, $id);
                if ($lot !== null) {
                    $lots[$id] = $lot;
                }
            }
        }

        $this->withdrawAddHelper->withLockedLots($lots, function () use ($entry, $entries): void {
            [$context] = $this->apply($entry, $entries);

            //New tags can not be saved together with undeleted ones, so create them first and start again
            $new_tags = [];
            foreach ($this->findNewTags($context) as $tag) {
                $new_tags[$tag->getNameKey()] ??= $tag->getName();
            }
            if ($new_tags !== []) {
                $id = $entry->getID();
                $this->em->clear();
                $entry = $this->em->find(AbstractLogEntry::class, $id) ?? throw new UndoNotPossibleException('log.undo.missing_data');

                foreach ($new_tags as $name) {
                    $this->em->persist(Tag::forAssignment($name));
                }
                $entries = $this->loadEntries($entry);
                $this->saveAsUndo($entry, $entries, $this->em->flush(...));
                [$context] = $this->apply($entry, $entries);
            }

            foreach ($context->getRemoved() as $element) {
                $this->em->remove($element);
            }
            $this->saveAsUndo($entry, $entries, fn() => $this->timeTravel->flush($context));
        });
    }

    /**
     * Runs the operation, so that the log entries created by it refer to the undone ones.
     *
     * @param  AbstractLogEntry  $entry Used for changes, that do not undo a certain entry
     * @param  AbstractLogEntry[]  $entries All entries of the undone request, newest first
     */
    private function saveAsUndo(AbstractLogEntry $entry, array $entries, \Closure $operation): void
    {
        $this->eventUndoHelper->setMode(EventUndoMode::UNDO);
        $this->eventUndoHelper->setUndoneEvent($entry, $entries);
        try {
            $operation();
        } finally {
            $this->eventUndoHelper->clearUndoneEvent();
        }
    }

    /**
     * Returns the tags, that have to be created because parts had them, but they do not exist anymore (e.g. as unused tags
     * are deleted automatically). They only need a special treatment, if other tags are undeleted.
     *
     * @return list<Tag> Contains multiple tags with the same name, if multiple parts get it
     */
    private function findNewTags(RevertContext $context): array
    {
        $undeleted = $context->getAllUndeleted();
        if (!array_any($undeleted, static fn(AbstractDBElement $element): bool => $element instanceof Tag)) {
            return [];
        }

        $result = [];
        foreach ([...$undeleted, ...($this->em->getUnitOfWork()->getIdentityMap()[Part::class] ?? [])] as $part) {
            $tags = $part instanceof Part ? $part->getTagEntities() : null;
            //Do not load the tags of parts, whose tags were not changed
            if ($tags === null || ($tags instanceof PersistentCollection && !$tags->isInitialized())) {
                continue;
            }
            foreach ($tags as $tag) {
                if ($tag->getID() === null) {
                    $result[] = $tag;
                }
            }
        }

        return $result;
    }

    /**
     * @return AbstractLogEntry[] The entries of the request, newest first
     */
    private function loadEntries(AbstractLogEntry $entry): array
    {
        $request_id = $entry->getRequestId();
        if ($request_id === null || !self::supports($entry)) {
            throw new UndoNotPossibleException('log.undo.request.not_supported');
        }

        //A large import can create too many entries to load all of them
        if ($this->repo->countChangesOfRequest($request_id, self::IGNORED_TYPES) > self::MAX_CHANGES) {
            throw new UndoNotPossibleException('log.undo.request.too_many_changes');
        }

        $entries = array_filter($this->repo->getEntriesOfRequest($request_id),
            static fn(AbstractLogEntry $log): bool => !in_array($log->getTargetType(), self::IGNORED_TYPES, true));
        if (array_any($entries, static fn(AbstractLogEntry $log): bool => in_array($log->getTargetType(), self::FORBIDDEN_TYPES, true))) {
            throw new UndoNotPossibleException('log.undo.request.contains_build');
        }

        return array_values($entries);
    }

    private function isChange(AbstractLogEntry $log): bool
    {
        return $log instanceof ElementCreatedLogEntry || $log instanceof ElementEditedLogEntry || $log instanceof ElementDeletedLogEntry;
    }

    /**
     * Applies the changes to the elements, without saving them. The elements to delete are only marked as removed.
     *
     * @param  AbstractLogEntry[]  $entries
     * @return array{RevertContext, list<array{label: string, reason: string, fields: string[]}>}
     */
    private function apply(AbstractLogEntry $entry, array $entries): array
    {
        $context = new RevertContext(true);
        $skipped = [];
        $skip = function (AbstractLogEntry $log, string $reason, array $fields = []) use (&$skipped, $context): void {
            $skipped[] = ['label' => $this->formatTarget($log, $context), 'reason' => 'log.undo.request.skipped.'.$reason, 'fields' => $fields];
        };

        //Elements that can only be found via their owner: the log only contains the base class of attachments
        $owners = [];
        //Whether the elements existed before and after the request. The entries are sorted from new to old
        $before = $after = $edits = [];
        foreach ($entries as $log) {
            if ($log instanceof CollectionElementDeleted) {
                $class = $log->getDeletedElementClass($this->entityConfigRegistry);
                $owners[LogTargetType::fromElementClass($class)->value.':'.$log->getDeletedElementID()] = [$class, $log->getTargetClass()];
            } elseif ($log instanceof ElementEditedLogEntry) {
                $edits[$this->key($log)][] = $log;
            } elseif ($log instanceof ElementCreatedLogEntry || $log instanceof ElementDeletedLogEntry) {
                $after[$this->key($log)] ??= $log;
                $before[$this->key($log)] = $log;
            }
        }
        $this->preload($entries);

        foreach ($entries as $log) {
            if (($this->isChange($log) || $log instanceof PartStockChangedLogEntry) && !$this->mayUndo($log, $owners[$this->key($log)][1] ?? null)) {
                throw new UndoNotPossibleException('log.undo.request.no_permission');
            }
        }

        $this->undeleteElements($before, $after, $owners, $context, $skip);
        $created = array_filter($after, static fn(AbstractLogEntry $log, string $key): bool => $log instanceof ElementCreatedLogEntry
            && $before[$key] instanceof ElementCreatedLogEntry, ARRAY_FILTER_USE_BOTH);
        [$moved_lots, $kept] = $this->undoStockMoves($entries, $created, $context, $skip);

        foreach ($edits as $key => $logs) {
            //Elements created by the request are deleted below
            if (!($before[$key] ?? null) instanceof ElementCreatedLogEntry) {
                $this->undoEdits($logs, isset($moved_lots[$key]) ? ['amount'] : [], $entry, $context, $skip);
            }
        }

        $this->removeElements($created, $kept, $entry, $context, $skip);

        return [$context, $skipped];
    }

    /**
     * @param  array<string, AbstractLogEntry>  $before
     * @param  array<string, AbstractLogEntry>  $after
     * @param  array<string, array{class-string<AbstractDBElement>, class-string<AbstractDBElement>}>  $owners
     * @param  \Closure(AbstractLogEntry, string, string[]=): void  $skip
     */
    private function undeleteElements(array $before, array $after, array $owners, RevertContext $context, \Closure $skip): void
    {
        $elements = [];
        foreach ($after as $key => $log) {
            if (!$log instanceof ElementDeletedLogEntry || !$before[$key] instanceof ElementDeletedLogEntry) {
                continue;
            }

            $class = $owners[$key][0] ?? $log->getTargetClass();
            if ($this->em->find($class, $log->getTargetID()) !== null) {
                $skip($log, 'already_restored');
            } elseif (!$log->hasOldDataInformation() || (new \ReflectionClass($class))->isAbstract()) {
                $skip($log, 'no_data');
            } elseif ($this->repo->getUndeleteDataForElement($class, $log->getTargetID()) !== $log) {
                //It was restored, and then deleted again
                $skip($log, 'deleted_later');
            } elseif ($this->timeTravel->isUniqueValueInUse($class, $log)) {
                //If it is a tag, the parts get the existing tag with the same name instead
                $skip($log, 'name_in_use');
            } else {
                $elements[$key] = [$class, $log->getTargetID()];
            }
        }

        foreach (array_keys($this->timeTravel->undeleteAll($elements, $context)) as $key) {
            $skip($after[$key], 'missing_element');
        }
    }

    /**
     * Moves the stock back. This is done relative to the current stock, so that newer changes are kept.
     *
     * @param  AbstractLogEntry[]  $entries
     * @param  array<string, AbstractLogEntry>  $created The creations by the request
     * @param  \Closure(AbstractLogEntry, string, string[]=): void  $skip
     * @return array{array<string, true>, array<string, string>} The keys of the moved lots, whose stock must not be
     *      changed otherwise, and the keys of the lots that must not be deleted, because they still contain moved stock
     */
    private function undoStockMoves(array $entries, array $created, RevertContext $context, \Closure $skip): array
    {
        $changes = array_filter($entries, static fn(AbstractLogEntry $log): bool => $log instanceof PartStockChangedLogEntry);
        $moves = array_filter($changes, static fn(PartStockChangedLogEntry $log): bool => $log->getInstockChangeType() === PartStockChangeType::MOVE);

        $lots = [];
        foreach ($moves as $move) {
            foreach ([$move->getTargetID(), $move->getMoveToTargetID()] as $id) {
                $lots[LogTargetType::PART_LOT->value.':'.$id] = true;
            }
            //The log contains the stock before the move, if the lot was deleted because of it
            $origin = $context->getUndeleted(PartLot::class, $move->getTargetID());
            if ($origin instanceof PartLot) {
                $origin->setAmount(0);
                $origin->getPart()?->addPartLot($origin);
            }
        }
        foreach ($changes as $change) {
            if (!in_array($change, $moves, true) && isset($lots[$this->key($change)])) {
                throw new UndoNotPossibleException('log.undo.stock_move_not_possible');
            }
        }

        $kept = [];
        foreach ($moves as $move) {
            if ($this->repo->isStockMoveUndone($move)) {
                $skip($move, 'stock_already_undone');
                continue;
            }

            $origin = $this->findElement(PartLot::class, $move->getTargetID(), $context);
            $target = $this->findElement(PartLot::class, $move->getMoveToTargetID(), $context);
            if (!$origin instanceof PartLot || !$target instanceof PartLot) {
                $skip($move, 'stock');
                $kept += $this->getPossibleTargets($move, $origin, $created);
                continue;
            }

            try {
                $this->withdrawAddHelper->move($target, $origin, $move->getChangeAmount(), undone_move: $move);
            } catch (StockConflictException) {
                $skip($move, 'stock');
                $kept += $this->getPossibleTargets($move, $origin, $created);
            }
        }

        return [$lots, $kept];
    }

    /**
     * Returns the keys of the created lots, that could contain the stock of the given move.
     *
     * @param  array<string, AbstractLogEntry>  $created
     * @return array<string, string> The values are the reason why the lot has to be kept
     */
    private function getPossibleTargets(PartStockChangedLogEntry $move, ?AbstractDBElement $origin, array $created): array
    {
        if ($move->getMoveToTargetID() !== null) {
            return [LogTargetType::PART_LOT->value.':'.$move->getMoveToTargetID() => 'stock_kept'];
        }

        //Older entries do not contain the ID of the target, if it was created together with the move
        $result = [];
        foreach ($created as $key => $log) {
            $lot = $log->getTargetClass() === PartLot::class ? $this->em->find(PartLot::class, $log->getTargetID()) : null;
            if ($lot !== null && (!$origin instanceof PartLot || $origin->getPart() === $lot->getPart())) {
                $result[$key] = 'stock_kept';
            }
        }

        return $result;
    }

    /**
     * @param  non-empty-list<ElementEditedLogEntry>  $logs All edits of an element, newest first
     * @param  string[]  $ignored_fields
     * @param  \Closure(AbstractLogEntry, string, string[]=): void  $skip
     */
    private function undoEdits(array $logs, array $ignored_fields, AbstractLogEntry $entry, RevertContext $context, \Closure $skip): void
    {
        $element = $this->findElement($logs[0]->getTargetClass(), $logs[0]->getTargetID(), $context);
        if ($element === null) {
            $skip($logs[0], 'deleted_later');
            return;
        }
        if (array_any($logs, static fn(ElementEditedLogEntry $log): bool => !$log->hasOldDataInformation())) {
            $skip($logs[0], 'no_data');
            return;
        }

        $newer_logs = $this->repo->getEditsByOtherRequests($logs[0]->getTargetType(), [$logs[0]->getTargetID()], $logs[0]->getID(), $entry->getRequestId());
        if (array_any($newer_logs, static fn(AbstractLogEntry $log): bool => $log instanceof ElementEditedLogEntry && $log->isChangeUnknown())) {
            $skip($logs[0], 'changed_later');
            return;
        }
        $newer = $this->getChangedFields($newer_logs);
        $fields = array_merge(...array_map(static fn(ElementEditedLogEntry $log): array => $log->getChangedFields(), $logs));
        $conflicts = array_values(array_unique(array_diff(array_intersect($fields, $newer), $ignored_fields)));
        if ($conflicts !== []) {
            $skip($logs[0], 'changed_later', $conflicts);
        }
        $ignored_fields = [...$ignored_fields, ...$conflicts];

        //The oldest edit contains the values from before the request
        $old_data = array_diff_key(array_merge(...array_map(static fn(ElementEditedLogEntry $log): array => $log->getOldData(), $logs)),
            array_flip($ignored_fields));
        $missing = $this->timeTravel->getFieldsWithMissingTarget($element, $old_data, $context);
        if ($missing !== []) {
            $skip($logs[0], 'missing_element', $missing);
            array_push($ignored_fields, ...$missing);
        }
        if ($element instanceof PartLot && isset($old_data['amount']) && $old_data['amount'] < $element->getReservedAmount()) {
            $skip($logs[0], 'stock_reserved', ['amount']);
            $ignored_fields[] = 'amount';
        }

        foreach ($logs as $log) {
            $this->timeTravel->undoEdit($element, $log, $ignored_fields, $context);
        }
    }

    /**
     * Returns the fields that have another value after the given edits of an element than before them. Edits that were
     * undone in the meantime do not matter, so that multiple requests can be undone one after another.
     *
     * @param  AbstractLogEntry[]  $logs Oldest first
     * @return string[]
     */
    private function getChangedFields(array $logs): array
    {
        $old = $new = $result = [];
        foreach ($logs as $log) {
            if ($log instanceof ElementEditedLogEntry) {
                foreach ($log->getChangedFields() as $field) {
                    $old[$field] ??= [$log->getOldData()[$field] ?? null, $log->hasOldDataInformation()];
                    //Without the new data (which is optional) it is unknown, whether the field has its old value again
                    $new[$field] = [$log->getNewData()[$field] ?? null, array_key_exists($field, $log->getNewData())];
                }
            }
        }
        foreach ($old as $field => [$old_value, $old_known]) {
            [$new_value, $new_known] = $new[$field];
            //The JSON in the log does not distinguish between integers and floats
            $equal = $old_value === $new_value || (is_numeric($old_value) && is_numeric($new_value)
                && !is_string($old_value) && !is_string($new_value) && (float) $old_value === (float) $new_value);
            if (!$old_known || !$new_known || !$equal) {
                $result[] = $field;
            }
        }

        return $result;
    }

    /**
     * Marks the elements created by the request as removed, if this does not affect anything else.
     *
     * @param  array<string, AbstractLogEntry>  $created
     * @param  array<string, string>  $kept The keys of elements that must be kept, and the reasons
     * @param  \Closure(AbstractLogEntry, string, string[]=): void  $skip
     */
    private function removeElements(array $created, array $kept, AbstractLogEntry $entry, RevertContext $context, \Closure $skip): void
    {
        //Elements that do not exist anymore are already in the wanted state
        $elements = array_filter(array_map(fn(AbstractLogEntry $log): ?AbstractDBElement => $this->em->find($log->getTargetClass(), $log->getTargetID()), $created));
        $kept = array_intersect_key($kept, $elements);
        $current_user = $this->security->getUser();
        foreach ($elements as $key => $element) {
            if ($element instanceof User && ($element->getID() === User::ID_ANONYMOUS
                || ($current_user instanceof User && $current_user->getID() === $element->getID()))) {
                $kept[$key] = 'protected_user';
            }
        }

        $by_type = [];
        foreach (array_keys($elements) as $key) {
            $by_type[$created[$key]->getTargetType()->value][$created[$key]->getTargetID()] = $created[$key]->getID();
        }
        foreach ($by_type as $type => $log_ids) {
            $edits = [];
            foreach ($this->repo->getEditsByOtherRequests(LogTargetType::from($type), array_keys($log_ids), min($log_ids), $entry->getRequestId()) as $edit) {
                $edits[$this->key($edit)][] = $edit;
            }
            foreach ($edits as $key => $logs) {
                //An edit without fields is also a change: e.g. a user has changed their password
                if (array_any($logs, static fn(AbstractLogEntry $log): bool => !$log instanceof ElementEditedLogEntry || $log->getChangedFields() === [])
                    || $this->getChangedFields($logs) !== []) {
                    $kept[$key] ??= 'element_changed_later';
                }
            }
        }

        $keys = new \WeakMap();
        foreach ($elements as $key => $element) {
            $keys[$element] = $key;
        }
        $usages = $elements === [] ? [] : $this->usageFinder->findUsages($elements);
        do {
            $count = count($kept);
            foreach ($usages as ['used' => $used, 'by' => $by, 'owned' => $owned]) {
                $user_key = $by === null ? null : ($keys[$by] ?? null);
                if ($user_key === null || isset($kept[$user_key])) {
                    $kept[$keys[$used]] ??= 'in_use';
                } elseif ($owned && isset($kept[$keys[$used]])) {
                    //E.g. the lots of a part that is kept
                    $kept[$user_key] ??= 'owner_kept';
                }
            }
        } while (count($kept) > $count);

        foreach ($elements as $key => $element) {
            if (isset($kept[$key])) {
                $skip($created[$key], $kept[$key]);
                continue;
            }
            if (!$this->security->isGranted('delete', $element)) {
                throw new UndoNotPossibleException('log.undo.request.no_permission');
            }
            $context->addRemoved($element);
        }
    }

    /**
     * @param  class-string<AbstractDBElement>|null  $owner_class The class of the element, the target was removed from
     */
    private function mayUndo(AbstractLogEntry $log, ?string $owner_class): bool
    {
        $class = $log->getTargetClass();
        //The voters of attachments and BOM entries do not know the revert operation, so their owner is decisive
        if (is_a($class, Attachment::class, true)) {
            $attachment = $this->em->find($class, $log->getTargetID());
            $owner = $attachment instanceof Attachment ? $attachment->getElement() : $owner_class;
            //Nothing is changed, if the attachment does not exist anymore and was not deleted by the request
            return $owner === null ? !$log instanceof ElementDeletedLogEntry : $this->security->isGranted('revert_element', $owner);
        }

        //The log only contains the base class of parameters, but the permissions depend on the element they belong to
        if (is_a($class, AbstractParameter::class, true)) {
            $subject = $this->em->find($class, $log->getTargetID()) ?? $owner_class;
            return $subject === null ? !$log instanceof ElementDeletedLogEntry : $this->security->isGranted('revert_element', $subject);
        }

        return $this->security->isGranted('revert_element', is_a($class, ProjectBOMEntry::class, true) ? Project::class : $class);
    }

    /**
     * Loads all changed elements at once, instead of using a query for each of them.
     * @param  AbstractLogEntry[]  $entries
     */
    private function preload(array $entries): void
    {
        $ids = [];
        foreach (array_filter($entries, $this->isChange(...)) as $log) {
            $ids[$log->getTargetClass()][] = $log->getTargetID();
        }
        foreach ($ids as $class => $class_ids) {
            $this->em->getRepository($class)->findBy(['id' => array_values(array_unique($class_ids))]);
        }
    }

    /**
     * @param  class-string<AbstractDBElement>  $class
     */
    private function findElement(string $class, ?int $id, RevertContext $context): ?AbstractDBElement
    {
        return $id === null ? null : ($context->getUndeleted($class, $id) ?? $this->em->find($class, $id));
    }

    private function key(AbstractLogEntry $log): string
    {
        return $log->getTargetType()->value.':'.$log->getTargetID();
    }

    private function formatTarget(AbstractLogEntry $log, RevertContext $context): string
    {
        $element = $this->findElement($log->getTargetClass(), $log->getTargetID(), $context);

        return $element === null
            ? $this->elementTypeNameGenerator->formatElementDeletedHTML($log->getTargetClass(), $log->getTargetID())
            : $this->formatLabel($element);
    }

    private function formatLabel(AbstractDBElement $element): string
    {
        return $this->elementTypeNameGenerator->formatLabelHTMLForEntity($element, true);
    }
}
