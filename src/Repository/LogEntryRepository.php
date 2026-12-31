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

namespace App\Repository;

use App\Entity\Base\AbstractDBElement;
use App\Entity\Contracts\TimeStampableInterface;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\LogSystem\PartStockChangeType;
use App\Entity\Parts\PartLot;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\UserSystem\User;
use App\Exceptions\NoUndeleteDataException;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * @template TEntityClass of AbstractLogEntry
 * @extends DBElementRepository<TEntityClass>
 */
class LogEntryRepository extends DBElementRepository
{
    public function findBy(array $criteria, ?array $orderBy = null, $limit = null, $offset = null): array
    {
        //Emulate a target element criteria by splitting it manually in the needed criterias
        if (isset($criteria['target']) && $criteria['target'] instanceof AbstractDBElement) {
            /** @var AbstractDBElement $element */
            $element = $criteria['target'];
            $criteria['target_id'] = $element->getID();
            $criteria['target_type'] = LogTargetType::fromElementClass($element);
            unset($criteria['target']);
        }

        return parent::findBy($criteria, $orderBy, $limit, $offset);
    }

    /**
     * Find log entries associated with the given element (the history of the element).
     *
     * @param AbstractDBElement $element The element for which the history should be generated
     * @param string  $order   By default, the newest entries are shown first. Change this to ASC to show the oldest entries first.
     * @param int|null              $limit
     * @param int|null              $offset
     *
     * @return AbstractLogEntry[]
     */
    public function getElementHistory(AbstractDBElement $element, string $order = 'DESC', ?int $limit = null, ?int $offset = null): array
    {
        //@phpstan-ignore-next-line Target is parsed dynamically in findBy
        return $this->findBy(['target' => $element], ['timestamp' => $order], $limit, $offset);
    }

    /**
     * Try to get a log entry that contains the information to undete a given element.
     *
     * @param string $class The class of the element that should be undeleted
     * @param int    $id    The ID of the element that should be deleted
     */
    public function getUndeleteDataForElement(string $class, int $id): ElementDeletedLogEntry
    {
        $qb = $this->createQueryBuilder('log');
        $qb->select('log')
            //->where('log INSTANCE OF App\Entity\LogSystem\ElementEditedLogEntry')
            ->where('log INSTANCE OF '.ElementDeletedLogEntry::class)
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->orderBy('log.timestamp', \SortDirection::Descending)
            //Timestamps only have a precision of seconds, so use the id as tiebreaker (higher id means newer entry)
            ->addOrderBy('log.id', \SortDirection::Descending)
            ->setMaxResults(1);

        $qb->setParameter('target_type', LogTargetType::fromElementClass($class));
        $qb->setParameter('target_id', $id);

        $query = $qb->getQuery();

        $results = $query->execute();

        if (empty($results)) {
            throw new NoUndeleteDataException('No undelete data could be found for this element');
        }

        return $results[0];
    }

    /**
     * Gets all log entries that are related to time travelling.
     *
     * @param AbstractDBElement $element The element for which the time travel data should be retrieved
     * @param \DateTimeInterface $until   Back to which timestamp should the data be got (including the timestamp)
     *
     * @return AbstractLogEntry[]
     */
    public function getTimetravelDataForElement(AbstractDBElement $element, \DateTimeInterface $until): array
    {
        $qb = $this->createQueryBuilder('log');
        $qb->select('log')
            ->where('log INSTANCE OF '.ElementEditedLogEntry::class)
            ->orWhere('log INSTANCE OF '.CollectionElementDeleted::class)
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->andWhere('log.timestamp >= :until')
            ->orderBy('log.timestamp', \SortDirection::Descending)
            //Timestamps only have a precision of seconds, but the changes must be reverted in the exact order
            ->addOrderBy('log.id', \SortDirection::Descending)
            ;

        $qb->setParameter('target_type', LogTargetType::fromElementClass($element));
        $qb->setParameter('target_id', $element->getID());
        $qb->setParameter('until', $until);


        $query = $qb->getQuery();

        return $query->execute();
    }

    /**
     * Check if the given element has existed at the given timestamp.
     * An element can be created multiple times, if it was deleted and undeleted again. Therefore, the first creation or
     * deletion after the timestamp is decisive: something that gets created did not exist before, while something that
     * gets deleted did.
     *
     * @return bool True if the element existed at the given timestamp
     */
    public function getElementExistedAtTimestamp(AbstractDBElement $element, \DateTimeInterface $timestamp): bool
    {
        $qb = $this->createQueryBuilder('log');
        $qb->select('log')
            ->where('log INSTANCE OF ('.ElementCreatedLogEntry::class.', '.ElementDeletedLogEntry::class.')')
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->andWhere('log.timestamp >= :until')
            ->orderBy('log.timestamp', \SortDirection::Ascending)
            ->addOrderBy('log.id', \SortDirection::Ascending)
            ->setMaxResults(1)
        ;

        $qb->setParameter('target_type', LogTargetType::fromElementClass($element));
        $qb->setParameter('target_id', $element->getID());
        $qb->setParameter('until', $timestamp);

        return !$qb->getQuery()->getOneOrNullResult() instanceof ElementCreatedLogEntry;
    }

    /**
     * Returns which of the given elements were created or changed (or had elements removed from their collections)
     * since the given timestamp.
     *
     * @param  int[]  $ids
     * @return int[] The IDs of the changed elements
     */
    public function getIDsChangedSince(LogTargetType $target_type, array $ids, \DateTimeInterface $since): array
    {
        if ($ids === []) {
            return [];
        }

        return array_map(intval(...), $this->createQueryBuilder('log')
            ->select('DISTINCT log.target_id')
            ->where('log INSTANCE OF ('.ElementCreatedLogEntry::class.', '.ElementEditedLogEntry::class.', '.CollectionElementDeleted::class.')')
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id IN (:ids)')
            ->andWhere('log.timestamp >= :since')
            ->setParameter('target_type', $target_type)
            ->setParameter('ids', $ids)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Returns the entries for the elements, that were removed from the collections of a deleted element, because they
     * were deleted together with it.
     *
     * @return CollectionElementDeleted[]
     */
    public function getElementsDeletedTogether(ElementDeletedLogEntry $entry): array
    {
        $qb = $this->createQueryBuilder('log')
            ->where('log INSTANCE OF '.CollectionElementDeleted::class)
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->orderBy('log.id', \SortDirection::Ascending)
            ->setParameter('target_type', $entry->getTargetType())
            ->setParameter('target_id', $entry->getTargetID());
        $this->restrictToSameOperation($qb, $entry);

        return array_values(array_filter($qb->getQuery()->getResult(),
            static fn(AbstractLogEntry $log): bool => $log instanceof CollectionElementDeleted));
    }

    /**
     * Returns the stock moves from or to the given part lot, that were done in the same operation as the given entry.
     *
     * @return PartStockChangedLogEntry[]
     */
    public function getStockMovesOfSameOperation(AbstractLogEntry $entry, int $lot_id): array
    {
        $qb = $this->createQueryBuilder('log')
            ->where('log INSTANCE OF '.PartStockChangedLogEntry::class)
            ->orderBy('log.id', \SortDirection::Ascending);
        $this->restrictToSameOperation($qb, $entry);

        return array_values(array_filter($qb->getQuery()->getResult(),
            static fn(AbstractLogEntry $log): bool => $log instanceof PartStockChangedLogEntry
                && $log->getInstockChangeType() === PartStockChangeType::MOVE
                && ($log->getTargetID() === $lot_id || $log->getMoveToTargetID() === $lot_id)));
    }

    /**
     * Checks if the stock of the given move was already moved back by undoing it (and this was not undone itself).
     */
    public function isStockMoveUndone(PartStockChangedLogEntry $move): bool
    {
        if ($move->getMoveToTargetID() === null) {
            return false;
        }

        //A move is logged for its origin, which is the target of the undone one
        $entries = $this->createQueryBuilder('log')
            ->where('log INSTANCE OF '.PartStockChangedLogEntry::class)
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->andWhere('log.id > :id')
            ->setParameter('target_type', LogTargetType::PART_LOT)
            ->setParameter('target_id', $move->getMoveToTargetID())
            ->setParameter('id', $move->getID())
            ->getQuery()
            ->getResult();

        return array_any($entries, fn(AbstractLogEntry $log): bool => $log instanceof PartStockChangedLogEntry
            && $log->getUndoneMoveID() === $move->getID() && !$this->isStockMoveUndone($log));
    }

    /**
     * Checks if stock was moved from or to the given lot since the given timestamp.
     */
    public function wasStockMovedSince(PartLot $lot, \DateTimeInterface $since): bool
    {
        //A move is only logged for its origin, which can be any lot of the part, or one that was deleted since then
        $lot_ids = [$lot->getID()];
        $part = $lot->getPart();
        foreach ($part->getPartLots() as $other) {
            $lot_ids[] = $other->getID();
        }
        foreach ($this->getTimetravelDataForElement($part, $since) as $entry) {
            if ($entry instanceof CollectionElementDeleted && $entry->getCollectionName() === 'partLots') {
                $lot_ids[] = $entry->getDeletedElementID();
            }
        }

        $entries = $this->createQueryBuilder('log')
            ->where('log INSTANCE OF '.PartStockChangedLogEntry::class)
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id IN (:ids)')
            ->andWhere('log.timestamp >= :since')
            ->setParameter('target_type', LogTargetType::PART_LOT)
            ->setParameter('ids', array_values(array_unique($lot_ids)))
            ->setParameter('since', $since)
            ->getQuery()
            ->getResult();

        return array_any($entries, static fn(AbstractLogEntry $log): bool => $log instanceof PartStockChangedLogEntry
            && $log->getInstockChangeType() === PartStockChangeType::MOVE
            && in_array($lot->getID(), [$log->getTargetID(), $log->getMoveToTargetID()], true));
    }

    /**
     * Returns the names of all fields of the target element, that were changed again after the given edit.
     * @return string[]
     */
    public function getFieldsChangedAfter(ElementEditedLogEntry $entry): array
    {
        $entries = $this->createQueryBuilder('log')
            ->where('log INSTANCE OF '.ElementEditedLogEntry::class)
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->andWhere('log.id > :id')
            ->setParameter('target_type', $entry->getTargetType())
            ->setParameter('target_id', $entry->getTargetID())
            ->setParameter('id', $entry->getID())
            ->getQuery()
            ->getResult();

        $fields = [];
        foreach ($entries as $log) {
            if ($log instanceof ElementEditedLogEntry) {
                $fields[] = $log->getChangedFields();
            }
        }

        return array_values(array_unique(array_merge(...$fields)));
    }

    /**
     * Counts the elements that were created, edited and deleted by the given request.
     * @param  LogTargetType[]  $ignored_types
     */
    public function countChangesOfRequest(Uuid $request_id, array $ignored_types): int
    {
        return (int) $this->createQueryBuilder('log')
            ->select('COUNT(log.id)')
            ->where('log INSTANCE OF ('.ElementCreatedLogEntry::class.', '.ElementEditedLogEntry::class.', '.ElementDeletedLogEntry::class.')')
            ->andWhere('log.request_id = :request_id')
            ->andWhere('log.target_type NOT IN (:ignored_types)')
            ->setParameter('request_id', $request_id, 'uuid')
            ->setParameter('ignored_types', $ignored_types)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Returns the entries created by the given request, newest first.
     * @return AbstractLogEntry[]
     */
    public function getEntriesOfRequest(Uuid $request_id): array
    {
        return $this->createQueryBuilder('log')
            ->where('log.request_id = :request_id')
            ->orderBy('log.id', \SortDirection::Descending)
            ->setParameter('request_id', $request_id, 'uuid')
            ->getQuery()
            ->getResult();
    }

    /**
     * Returns the edits of the given elements (and of their collections), that were done after the given request,
     * oldest first.
     * @param  int[]  $ids
     * @param  int  $min_id Only entries with a higher ID are returned
     * @return list<ElementEditedLogEntry|CollectionElementDeleted>
     */
    public function getEditsByOtherRequests(LogTargetType $target_type, array $ids, int $min_id, Uuid $request_id): array
    {
        $entries = $this->createQueryBuilder('log')
            ->where('log INSTANCE OF ('.ElementEditedLogEntry::class.', '.CollectionElementDeleted::class.')')
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id IN (:ids)')
            ->andWhere('log.id > :min_id')
            ->andWhere('log.request_id != :request_id OR log.request_id IS NULL')
            ->orderBy('log.id', \SortDirection::Ascending)
            ->setParameter('target_type', $target_type)
            ->setParameter('ids', $ids)
            ->setParameter('min_id', $min_id)
            ->setParameter('request_id', $request_id, 'uuid')
            ->getQuery()
            ->getResult();

        return array_values(array_filter($entries, static fn(AbstractLogEntry $log): bool => $log instanceof ElementEditedLogEntry
            || $log instanceof CollectionElementDeleted));
    }

    /**
     * Counts the log entries of the given type, that are older than the given date.
     * @param  class-string<AbstractLogEntry>  $type
     */
    public function countOlderThan(string $type, \DateTimeInterface $date): int
    {
        return (int) $this->createQueryBuilder('log')
            ->select('COUNT(log.id)')
            ->where('log INSTANCE OF '.$type)
            ->andWhere('log.timestamp < :date')
            ->setParameter('date', $date)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Deletes all log entries of the given type, that are older than the given date.
     * @param  class-string<AbstractLogEntry>  $type
     * @return int The number of deleted entries
     */
    public function deleteOlderThan(string $type, \DateTimeInterface $date): int
    {
        return (int) $this->createQueryBuilder('log')
            ->delete()
            ->where('log INSTANCE OF '.$type)
            ->andWhere('log.timestamp < :date')
            ->setParameter('date', $date)
            ->getQuery()
            ->execute();
    }

    /**
     * Restricts the query to log entries that belong to the same operation (request) as the given entry.
     */
    private function restrictToSameOperation(QueryBuilder $qb, AbstractLogEntry $entry): void
    {
        //A console command can do many operations with the same request ID, and old log entries do not have one at all,
        //so the entries must also have been created at almost the same time
        $tolerance = $entry->getRequestId() === null ? 2 : 60;
        $qb->andWhere('log.timestamp BETWEEN :operation_start AND :operation_end')
            ->setParameter('operation_start', $entry->getTimestamp()->modify("-$tolerance seconds"))
            ->setParameter('operation_end', $entry->getTimestamp()->modify("+$tolerance seconds"));

        if ($entry->getRequestId() === null) {
            $qb->andWhere('log.request_id IS NULL');
        } else {
            $qb->andWhere('log.request_id = :request_id')
                ->setParameter('request_id', $entry->getRequestId(), 'uuid');
        }
    }

    /**
     * Gets the last log entries ordered by timestamp.
     *
     * @param  int|null  $limit
     * @param  int|null  $offset
     */
    public function getLogsOrderedByTimestamp(string $order = 'DESC', ?int $limit = null, ?int $offset = null): array
    {
        //Order by timestamp first, and use the ID as a tiebreaker, as the timestamp is not guaranteed to be unique
        //(e.g. multiple log entries created within the same fixture load or request) and the row order for equal
        //timestamps is not deterministic across all database platforms (e.g. PostgreSQL vs. MySQL/SQLite).
        return $this->findBy([], ['timestamp' => $order, 'id' => $order], $limit, $offset);
    }

    /**
     * Gets the target element associated with the logentry.
     *
     * @return AbstractDBElement|null returns the associated DBElement or null if the log either has no target or the element
     *                                was deleted from DB
     *
     */
    public function getTargetElement(AbstractLogEntry $logEntry): ?AbstractDBElement
    {
        $class = $logEntry->getTargetClass();
        $id = $logEntry->getTargetID();

        if (null === $class || null === $id) {
            return null;
        }

        return $this->getEntityManager()->find($class, $id);
    }

    /**
     * The maximum difference (in seconds) between the last modification timestamp of an element and the timestamp of
     * the log entry, so that the user of the log entry is considered to be the last editing user.
     */
    public const LAST_EDITING_USER_MAX_TIME_DIFFERENCE = 2;

    /**
     * Returns the last user that has edited the given element.
     * If the element has a last modified timestamp, which differs from the timestamp of the found log entry more than
     * $maxTimeDifference seconds, null is returned, as the log entry most likely does not belong to the last modification
     * (e.g. because it was not logged). Pass null to disable this check.
     *
     * @param bool $includeRelatedElements If true, changes of related elements (attachments, parameters, orderdetails, pricedetails),
     *  which also update the last modified timestamp of the element, are considered as edits of the element too.
     * @return User|null a user object, or null if no user could be determined
     */
    public function getLastEditingUser(AbstractDBElement $element, ?int $maxTimeDifference = self::LAST_EDITING_USER_MAX_TIME_DIFFERENCE,
        bool $includeRelatedElements = true): ?User
    {
        $qb = $this->createQueryBuilder('log');
        //See getLastUser() why the join with the user is important
        $qb->select('log')
            ->addSelect('user')
            ->leftJoin('log.user', 'user')
            ->orderBy('log.timestamp', \SortDirection::Descending)
            //Use id as fallback, if timestamp is the same (higher id means newer entry)
            ->addOrderBy('log.id', \SortDirection::Descending)
            ->setMaxResults(1);

        //Creation (which also sets the last modified timestamp) and edits of the element itself, or removal of elements
        //from one of its collections
        $conditions = $qb->expr()->orX(
            'log INSTANCE OF ('.ElementCreatedLogEntry::class.', '.ElementEditedLogEntry::class.', '.CollectionElementDeleted::class.')'
            .' AND log.target_type = :target_type AND log.target_id = :target_id'
        );
        $qb->setParameter('target_type', LogTargetType::fromElementClass($element));
        $qb->setParameter('target_id', $element->getID());

        //Creating or editing related elements (attachments, parameters, etc.) also changes the last modified timestamp
        //of the element, so we have to take them into account too. Each condition uses the (type, target_type, target_id)
        //index, so the whole query can be resolved via index range scans.
        foreach ($includeRelatedElements ? $this->getRelatedElementIDs($element) : [] as $i => [$target_type, $ids]) {
            $conditions->add('log INSTANCE OF ('.ElementCreatedLogEntry::class.', '.ElementEditedLogEntry::class.')'
                ." AND log.target_type = :related_type_{$i} AND log.target_id IN (:related_ids_{$i})");
            $qb->setParameter("related_type_{$i}", $target_type);
            $qb->setParameter("related_ids_{$i}", $ids);
        }

        $qb->where($conditions);

        //Newer entries can not describe the last modification (e.g. removing a part from a project does not modify the part)
        if ($maxTimeDifference !== null && $element instanceof TimeStampableInterface && $element->getLastModified() !== null) {
            $qb->andWhere('log.timestamp <= :latest')
                ->setParameter('latest', \DateTimeImmutable::createFromInterface($element->getLastModified())->modify("+$maxTimeDifference seconds"));
        }

        /** @var AbstractLogEntry[] $results */
        $results = $qb->getQuery()->execute();
        if (!isset($results[0])) {
            return null;
        }

        //If the log entry is too far away from the last modification, it does not describe the last modification
        if ($maxTimeDifference !== null && $element instanceof TimeStampableInterface && $element->getLastModified() !== null) {
            $difference = abs($element->getLastModified()->getTimestamp() - $results[0]->getTimestamp()->getTimestamp());
            if ($difference > $maxTimeDifference) {
                return null;
            }
        }

        return $results[0]->getUser();
    }

    /**
     * Returns the IDs of the elements, whose changes also update the last modified timestamp of the given element
     * (attachments, parameters, orderdetails and their pricedetails), grouped by their log target type.
     * @return list<array{LogTargetType, non-empty-list<int>}>
     */
    private function getRelatedElementIDs(AbstractDBElement $element): array
    {
        if ($element->getID() === null) {
            return [];
        }

        $em = $this->getEntityManager();
        $metadata = $em->getClassMetadata($element::class);

        $result = [];
        foreach (['attachments', 'parameters', 'orderdetails'] as $field) {
            if (!$metadata->hasAssociation($field) || !$metadata->isCollectionValuedAssociation($field)) {
                continue;
            }

            $targetClass = $metadata->getAssociationTargetClass($field);
            $collection = $metadata->getFieldValue($element, $field);

            //If the collection is already loaded, we can use it directly and save a query
            if ($collection instanceof Collection && !($collection instanceof PersistentCollection && !$collection->isInitialized())) {
                $ids = $collection->map(static fn (AbstractDBElement $e) => $e->getID())
                    ->filter(static fn (?int $id) => $id !== null)
                    ->getValues();
            } else {
                $ids = $em->createQueryBuilder()
                    ->select('e.id')
                    ->from($targetClass, 'e')
                    ->where('e.'.$metadata->getAssociationMappedByTargetField($field).' = :element')
                    ->setParameter('element', $element)
                    ->getQuery()
                    ->getSingleColumnResult();
            }

            if ($ids === []) {
                continue;
            }

            $result[] = [LogTargetType::fromElementClass($targetClass), $ids];

            //Changes of pricedetails update the timestamp of the orderdetail and therefore of the part too
            if ($field === 'orderdetails') {
                $pricedetailIDs = $em->createQueryBuilder()
                    ->select('p.id')
                    ->from(Pricedetail::class, 'p')
                    ->where('p.orderdetail IN (:orderdetails)')
                    ->setParameter('orderdetails', $ids)
                    ->getQuery()
                    ->getSingleColumnResult();

                if ($pricedetailIDs !== []) {
                    $result[] = [LogTargetType::PRICEDETAIL, $pricedetailIDs];
                }
            }
        }

        return $result;
    }

    /**
     * Returns the user that has created the given element.
     *
     * @return User|null a user object, or null if no user could be determined
     */
    public function getCreatingUser(AbstractDBElement $element): ?User
    {
        return $this->getLastUser($element, ElementCreatedLogEntry::class);
    }

    /**
     * Returns the last user that has created a log entry with the given class on the given element.
     * @param  AbstractDBElement  $element
     * @param  string  $log_class
     * @return User|null
     */
    protected function getLastUser(AbstractDBElement $element, string $log_class): ?User
    {
        $qb = $this->createQueryBuilder('log');
        /**
         * The select and join with user here are important, to get true null user values, if the user was deleted.
         * This happens for sqlite database, before the SET NULL constraint was added, and doctrine generates a proxy
         * entity which fails to resolve, without this line.
         * This was the cause of issue #414 (https://github.com/Part-DB/Part-DB-server/issues/414)
         */
        $qb->select('log')
            ->addSelect('user')
            ->where('log INSTANCE OF '.$log_class)
            ->leftJoin('log.user', 'user')
            ->andWhere('log.target_type = :target_type')
            ->andWhere('log.target_id = :target_id')
            ->orderBy('log.timestamp', \SortDirection::Descending)
            //Use id as fallback, if timestamp is the same (higher id means newer entry)
            ->addOrderBy('log.id', \SortDirection::Descending)
        ;

        $qb->setParameter('target_type', LogTargetType::fromElementClass($element));
        $qb->setParameter('target_id', $element->getID());

        $query = $qb->getQuery();
        $query->setMaxResults(1);

        /** @var AbstractLogEntry[] $results */
        $results = $query->execute();
        if (isset($results[0])) {
            return $results[0]->getUser();
        }

        return null;
    }
}
