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

namespace App\Repository;

use App\Doctrine\Helpers\FieldHelper;
use App\Entity\Attachments\Attachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Parameters\AbstractParameter;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use ReflectionClass;

/**
 * @template TEntityClass of AbstractDBElement
 * @extends EntityRepository<TEntityClass>
 * @see \App\Tests\Repository\DBElementRepositoryTest
 */
class DBElementRepository extends EntityRepository
{
    /** The largest value of an ID (32-bit integer) */
    private const MAX_ID = 2_147_483_647;

    private array $find_elements_by_id_cache = [];

    /**
     * Changes the ID of the given element to a new value.
     * You should only use it to undelete former existing elements, everything else is most likely a bad idea!
     *
     * @param AbstractDBElement $element The element whose ID should be changed
     * @phpstan-param TEntityClass $element
     * @param int     $new_id  The new ID
     */
    public function changeID(AbstractDBElement $element, int $new_id): void
    {
        $qb = $this->createQueryBuilder('element');
        $q = $qb->update($element::class, 'element')
            ->set('element.id', $new_id)
            ->where('element.id = ?1')
            ->setParameter(1, $element->getID())
            ->getQuery();

        //Do the renaming
        $q->execute();

        $this->setField($element, 'id', $new_id);
        $this->advanceIDSequence();
    }

    /**
     * PostgreSQL does not notice if an ID is changed, and would use the same ID again for a new element later.
     * The sequence is never set back, as the IDs of deleted elements must not be reused (e.g. they are used in the log).
     */
    private function advanceIDSequence(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        $table = $this->getClassMetadata()->getTableName();
        $connection->executeStatement(sprintf(
            'SELECT setval(seq.name, GREATEST(nextval(seq.name), (SELECT MAX(id) FROM %s))) FROM (SELECT pg_get_serial_sequence(:table, \'id\')::regclass AS name) seq',
            $connection->quoteSingleIdentifier($table)
        ), ['table' => $table]);
    }

    /**
     * Find all elements that match a list of IDs.
     * They are ordered by IDs in an ascending order.
     * @return AbstractDBElement[]
     * @phpstan-return list<TEntityClass>
     */
    public function getElementsFromIDArray(array $ids): array
    {
        //IDs outside the range of the database column can not exist, and PostgreSQL would throw an error for them
        $ids = array_values(array_filter($ids, static fn (int|string $id): bool => (int) $id > 0 && (int) $id <= self::MAX_ID));
        if ($ids === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('element');
        $q = $qb->select('element')
            ->where('element.id IN (?1)')
            ->setParameter(1, $ids)
            ->orderBy('element.id', \SortDirection::Ascending)
            ->getQuery();

        return $q->getResult();
    }

    /**
     * Loads the elements with the given IDs and locks their rows in the database (pessimistic write lock), so that
     * they can not be changed by concurrent requests until the running transaction ends. Must be called inside a
     * transaction. The rows are locked in the order of their IDs, so that concurrent requests can not deadlock each other.
     *
     * A query is used instead of EntityManager::refresh()/lock(): refreshing also joins eagerly fetched (nullable)
     * associations, and PostgreSQL does not allow "FOR UPDATE" on the nullable side of an outer join. Also, refresh()
     * silently keeps the old state of an element whose row was deleted in the meantime, while this method does not
     * return it.
     *
     * @param  int[]  $ids
     * @param  bool  $refresh Whether already loaded elements are overwritten with the current (locked) database state.
     *                        Unsaved changes of these elements are discarded then.
     * @return array<int, AbstractDBElement> The locked elements that (still) exist, by ID
     * @phpstan-return array<int, TEntityClass>
     */
    public function findAndLockByIDs(array $ids, bool $refresh = true): array
    {
        if (!$this->getEntityManager()->getConnection()->isTransactionActive()) {
            throw new \LogicException('Elements can only be locked inside a transaction!');
        }

        if ($ids === []) {
            return [];
        }

        $query = $this->createQueryBuilder('element')
            ->where('element.id IN (:ids)')
            ->orderBy('element.id', \SortDirection::Ascending)
            ->setParameter('ids', array_values(array_unique($ids)))
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE);
        //Doctrine only checks whether the hint is set, not its value, so it must not be set at all to keep the elements
        if ($refresh) {
            $query->setHint(Query::HINT_REFRESH, true);
        }

        $by_id = [];
        foreach ($query->getResult() as $element) {
            $by_id[$element->getID()] = $element;
        }

        return $by_id;
    }

    /**
     * Returns the elements with the given IDs in the same order, as they were given in the input array.
     *
     * @param  array  $ids
     * @return array
     */
    public function findByIDInMatchingOrder(array $ids): array
    {
        //If no IDs are given, return an empty array
        if (count($ids) === 0) {
            return [];
        }

        //Ensure that all IDs are integers and none is null
        foreach ($ids as $id) {
            if (!is_int($id)) {
                throw new \InvalidArgumentException('Non-integer ID given to findByIDInMatchingOrder: ' . var_export($id, true));
            }
        }

        $cache_key = implode(',', $ids);

        //Check if the result is already cached
        if (isset($this->find_elements_by_id_cache[$cache_key])
            && $this->areElementsManaged($this->find_elements_by_id_cache[$cache_key])) {
            return $this->find_elements_by_id_cache[$cache_key];
        }

        //Otherwise do the query
        $qb = $this->createQueryBuilder('element');
        $qb->select('element')
            ->where('element.id IN (?1)')
            ->setParameter(1, $ids);

        //Order the results in the same order as the IDs in the input array
        FieldHelper::addOrderByFieldParam($qb, 'element.id', 1);

        $q = $qb->getQuery();

        $result = $q->getResult();

        //Cache the result
        $this->find_elements_by_id_cache[$cache_key] = $result;

        return $result;
    }

    /**
     * The elements in the result array will be sorted, so that their order of their IDs matches the order of the IDs in the input array.
     * @param  array  $result_array
     * @phpstan-param list<TEntityClass> $result_array
     * @param  int[]  $ids
     * @return void
     */
    protected function sortResultArrayByIDArray(array &$result_array, array $ids): void
    {
        usort($result_array, static fn(AbstractDBElement $a, AbstractDBElement $b) => array_search($a->getID(), $ids, true) <=> array_search($b->getID(), $ids, true));
    }

    /**
     * Checks if the given (cached) elements are still known to the entity manager. This is not the case anymore, after it
     * was cleared, which happens between two requests in worker mode, where the repositories are reused.
     * @param  AbstractDBElement[]  $elements
     */
    protected function areElementsManaged(array $elements): bool
    {
        $em = $this->getEntityManager();

        return array_all($elements, static fn (AbstractDBElement $element): bool => $em->contains($element));
    }

    protected function setField(AbstractDBElement $element, string $field, int $new_value): void
    {
        $reflection = new ReflectionClass($element::class);
        $property = $reflection->getProperty($field);
        $property->setValue($element, $new_value);
    }

    /**
     * Loads the elements of all given attachments or parameters with one query per type of element, instead
     * of one query per element when they are accessed.
     *
     * @param  array<Attachment|AbstractParameter>  $entries
     */
    public function preloadElements(array $entries): void
    {
        $em = $this->getEntityManager();

        $ids = [];
        foreach ($entries as $entry) {
            $element = $entry->getElement();
            if ($element !== null && $em->isUninitializedObject($element)) {
                $ids[$em->getClassMetadata($element::class)->getName()][$element->getID()] = $element->getID();
            }
        }

        foreach ($ids as $class => $class_ids) {
            //The number of parameters of a query is limited
            foreach (array_chunk($class_ids, 1000) as $chunk) {
                //The elements are already managed, so this only initializes them
                $em->createQueryBuilder()
                    ->select('element')
                    ->from($class, 'element')
                    ->where('element.id IN (:ids)')
                    ->setParameter('ids', $chunk)
                    ->getQuery()
                    ->getResult();
            }
        }
    }
}
