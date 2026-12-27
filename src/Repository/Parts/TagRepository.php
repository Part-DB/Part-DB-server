<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Repository\Parts;

use App\Entity\Base\AbstractPartsContainingDBElement;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Repository\AbstractPartsContainingRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;

/**
 * Unlike for the other data structures, a part can have any number of tags, so the parts of a tag are found through
 * the tag collection of the parts instead of a single field.
 * @extends AbstractPartsContainingRepository<Tag>
 */
class TagRepository extends AbstractPartsContainingRepository
{
    public function getParts(object $element, \SortDirection $nameOrderDirection = \SortDirection::Ascending): array
    {
        if (!$element instanceof Tag) {
            throw new InvalidArgumentException('$element must be a Tag!');
        }

        return $this->createPartsWithTagsQuery([$element])
            ->orderBy('NATSORT(part.name)', $nameOrderDirection)
            ->getQuery()
            ->getResult();
    }

    public function getPartsCount(object $element): int
    {
        if (!$element instanceof Tag) {
            throw new InvalidArgumentException('$element must be a Tag!');
        }

        return $this->countPartsWithTags([$element]);
    }

    /**
     * A part which has several tags of the subtree is only counted once.
     */
    public function getPartsCountRecursive(AbstractPartsContainingDBElement $element): int
    {
        if (!$element instanceof Tag) {
            throw new InvalidArgumentException('$element must be a Tag!');
        }

        return $this->countPartsWithTags($this->getSubtree($element));
    }

    /**
     * Returns the parts which have the given tag or one of its descendants, each part only once, ordered by name.
     * @return Part[]
     */
    public function getPartsRecursive(AbstractPartsContainingDBElement $element): array
    {
        if (!$element instanceof Tag) {
            throw new InvalidArgumentException('$element must be a Tag!');
        }

        return $this->createPartsWithTagsQuery($this->getSubtree($element))
            ->orderBy('NATSORT(part.name)', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Finds the tag with the given name, compared case-insensitively (by the key of the name, see Tag::nameKey()).
     *
     * The comparison is done by the database, as its unique index of the keys decides which names are the same:
     * MySQL for example also treats keys which only differ in accents as equal.
     */
    public function findOneByName(string $name): ?Tag
    {
        return $this->createQueryBuilder('tag')
            ->where('tag.nameKey = :key')
            ->setParameter('key', Tag::nameKey($name))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Used by the UniqueEntity constraint of Tag: a tag name has to be unique across all tags (not only among the
     * siblings, like for the other data structures), and two names which only differ in case are the same tag.
     * @param  array{name: string}  $criteria
     * @return Tag[]
     */
    public function findForUniquenessCheck(array $criteria): array
    {
        $tag = $this->findOneByName($criteria['name']);

        return $tag !== null ? [$tag] : [];
    }

    /**
     * Returns the names of the tags beginning with the given keyword, ordered by name.
     * @return string[]
     */
    public function findNamesStartingWith(string $keyword, int $limit): array
    {
        return array_column($this->findTagsStartingWith($keyword, $limit), 'name');
    }

    /**
     * Returns the names of the tags beginning with the given keyword, ordered by name, together with the information
     * if the tag can be assigned to parts (is not marked as not selectable).
     * @return list<array{name: string, selectable: bool}>
     */
    public function findTagsStartingWith(string $keyword, int $limit): array
    {
        $rows = $this->createQueryBuilder('tag')
            ->select('tag.name AS name', 'tag.not_selectable AS notSelectable')
            ->where('ILIKE(tag.nameKey, :keyword) = TRUE')
            ->setParameter('keyword', addcslashes(Tag::nameKey($keyword), '%_\\').'%')
            ->orderBy('tag.name', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => ['name' => $row['name'], 'selectable' => !$row['notSelectable']],
            $rows
        );
    }

    /**
     * Returns the names of the given tag and all tags below it.
     * @return list<string>
     */
    public function getSubtreeNames(Tag $tag): array
    {
        return array_values(array_map(static fn(Tag $t): string => $t->getName(), $this->getSubtree($tag)));
    }

    /**
     * @param  Tag[]  $tags
     */
    private function countPartsWithTags(array $tags): int
    {
        if ($tags === []) {
            return 0;
        }

        return (int) $this->createPartsWithTagsQuery($tags)
            ->select('COUNT(part.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param  Tag[]  $tags
     */
    private function createPartsWithTagsQuery(array $tags): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('part')
            ->from(Part::class, 'part')
            ->where('EXISTS (SELECT _tag FROM '.Tag::class.' _tag WHERE _tag MEMBER OF part.tagEntities AND _tag IN (:tags))')
            ->setParameter('tags', $tags);
    }

    /**
     * Locks the rows of the tags with the given IDs which are deleted automatically (see Tag::isAutoDelete()) for
     * writing, until the current transaction ends. As adding a part to a tag checks the foreign key on the tag row,
     * this waits for pending assignments of these tags, and blocks new ones. Must be called inside a transaction.
     * @param int[] $ids
     */
    public function lockAutoDeleteTags(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->createQueryBuilder('tag')
            ->where('tag.id IN (:ids)')
            ->andWhere('tag.autoDelete = true')
            //A fixed order prevents deadlocks between concurrent cleanups
            ->orderBy('tag.id', \SortDirection::Ascending)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    /**
     * Returns the tags with the given IDs which are deleted automatically (see Tag::isAutoDelete()), and are not used
     * by any part and not the parent of another tag anymore.
     * @param int[] $ids
     * @return Tag[]
     */
    public function findUnusedAutoDeleteTags(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('tag')
            ->where('tag.id IN (:ids)')
            ->andWhere('tag.autoDelete = true')
            ->andWhere('NOT EXISTS (SELECT part.id FROM '.Part::class.' part WHERE tag MEMBER OF part.tagEntities)')
            ->andWhere('NOT EXISTS (SELECT child.id FROM '.Tag::class.' child WHERE child.parent = tag)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }
}
