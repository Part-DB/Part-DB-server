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

use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\AlternativeNames\AbstractAlternativeName;
use App\Helpers\Trees\StructuralDBElementIterator;
use App\Helpers\Trees\TreeViewNode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use RecursiveIteratorIterator;

/**
 * @see \App\Tests\Repository\StructuralDBElementRepositoryTest
 * @template TEntityClass of AbstractStructuralDBElement
 * @extends AttachmentContainingDBElementRepository<TEntityClass>
 */
class StructuralDBElementRepository extends AttachmentContainingDBElementRepository
{
    /**
     * @var array An array containing all new entities created by getNewEntityByPath.
     * This is used to prevent creating multiple entities for the same path.
     */
    private array $new_entity_cache = [];

    /** @var \WeakReference<UnitOfWork>|null The unit of work, for which the new_entity_cache was built */
    private ?\WeakReference $new_entity_cache_uow = null;

    /** @var int The maximum depth of a subtree, before getSubtree() throws an error */
    private const SUBTREE_DEPTH_LIMIT = 50;

    public function __construct(EntityManagerInterface $em, ClassMetadata $class)
    {
        parent::__construct($em, $class);

        $em->getEventManager()->addEventListener(Events::onClear, $this);
    }

    /**
     * The new entities are not known to the entity manager anymore after it was cleared, so they must not be reused.
     * This also happens between two requests in worker mode, where the repositories are reused.
     */
    public function onClear(): void
    {
        $this->new_entity_cache = [];
    }

    /**
     * Finds all nodes for the given parent node, ordered by name in a natural sort way
     * @param  AbstractStructuralDBElement|null  $parent
     * @param  \SortDirection  $nameOrdering  The ordering of the names
     * @return array
     */
    public function findNodesForParent(?AbstractStructuralDBElement $parent, \SortDirection $nameOrdering = \SortDirection::Ascending): array
    {
        $qb = $this->createQueryBuilder('e');
        $qb->select('e')
            ->orderBy('NATSORT(e.name)', $nameOrdering);

        if ($parent !== null) {
            $qb->where('e.parent = :parent')
                ->setParameter('parent', $parent);
        } else {
            $qb->where('e.parent IS NULL');
        }
        //@phpstan-ignore-next-line [parent is only defined by the sub classes]
        return $qb->getQuery()->getResult();
    }

    /**
     * Finds all nodes without a parent node. They are our root nodes.
     *
     * @return AbstractStructuralDBElement[]
     */
    public function findRootNodes(): array
    {
        return $this->findNodesForParent(null);
    }

    public function countRootNodes(): int
    {
        return $this->count(['parent' => null]);
    }

    /**
     * Returns the given element and all its descendants, depth-first, with the children of each element ordered by
     * name (like getChildren()). The subtree is loaded with one query per tree level.
     * @phpstan-param TEntityClass $element
     * @return AbstractStructuralDBElement[]
     * @phpstan-return list<TEntityClass>
     */
    public function getSubtree(AbstractStructuralDBElement $element): array
    {
        //parent ID => children
        $children_of = [];
        $seen = [$element->getID() => true];
        $level = [$element];
        $depth = 0;
        while ($level !== []) {
            if (++$depth > self::SUBTREE_DEPTH_LIMIT) {
                throw new \RuntimeException('Recursion limit reached!');
            }

            $next_level = [];
            foreach (array_chunk($level, 1000) as $chunk) {
                $qb = $this->createQueryBuilder('e')
                    ->where('e.parent IN (:parents)')
                    ->setParameter('parents', $chunk)
                    ->orderBy('e.name', \SortDirection::Ascending);
                //@phpstan-ignore-next-line [parent is only defined by the sub classes]
                $children = $qb->getQuery()->getResult();
                foreach ($children as $child) {
                    //Stop at loops in the tree
                    if (isset($seen[$child->getID()])) {
                        continue;
                    }
                    $seen[$child->getID()] = true;
                    $children_of[$child->getParent()->getID()][] = $child;
                    $next_level[] = $child;
                }
            }
            $level = $next_level;
        }

        $elements = [];
        $stack = [$element];
        while ($stack !== []) {
            $current = array_pop($stack);
            $elements[] = $current;
            foreach (array_reverse($children_of[$current->getID()] ?? []) as $child) {
                $stack[] = $child;
            }
        }

        return $elements;
    }

    /**
     * Gets a tree of TreeViewNode elements. The root elements has $parent as parent.
     * The treeview is generic, that means the href are null and ID values are set.
     *
     * @param  AbstractStructuralDBElement|null  $parent  the parent the root elements should have
     * @phpstan-param TEntityClass|null $parent
     *
     * @return TreeViewNode[]
     */
    public function getGenericNodeTree(?AbstractStructuralDBElement $parent = null): array
    {
        $result = [];

        $entities = $this->findNodesForParent($parent);
        foreach ($entities as $entity) {
            /** @var AbstractStructuralDBElement $entity */
            //Make a recursive call to find all children nodes
            $children = $this->getGenericNodeTree($entity);
            $node = new TreeViewNode($entity->getName(), null, $children);
            //Set the ID of this entity to later be able to reconstruct the URL
            $node->setId($entity->getID());
            $result[] = $node;
        }

        return $result;
    }

    /**
     * Gets a flattened hierarchical tree. Useful for generating option lists.
     *
     * @param AbstractStructuralDBElement|null $parent This entity will be used as root element. Set to null, to use global root
     * @phpstan-param TEntityClass|null $parent
     * @return AbstractStructuralDBElement[] a flattened list containing the tree elements
     * @phpstan-return array<int, TEntityClass>
     */
    public function getFlatList(?AbstractStructuralDBElement $parent = null): array
    {
        $result = [];

        $entities = $this->findNodesForParent($parent);

        $elementIterator = new StructuralDBElementIterator($entities);
        $recursiveIterator = new RecursiveIteratorIterator($elementIterator, RecursiveIteratorIterator::SELF_FIRST);
        //$result = iterator_to_array($recursiveIterator);

        //We can not use iterator_to_array here, or we get only the parent elements
        foreach ($recursiveIterator as $item) {
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Creates a structure of AbstractStructuralDBElements from a path separated by $separator, which splits the various levels.
     * This function will try to use existing elements, if they are already in the database. If not, they will be created.
     * An array of the created elements will be returned, with the last element being the deepest element.
     * @return AbstractStructuralDBElement[]
     * @phpstan-return array<int, TEntityClass>
     */
    public function getNewEntityFromPath(string $path, string $separator = '->'): array
    {
        $parent = null;
        $result = [];
        foreach (explode($separator, $path) as $name) {
            $name = trim($name);
            if ('' === $name) {
                continue;
            }

            //Use the cache to prevent creating multiple entities for the same path
            $entity = $this->getNewEntityFromCache($name, $parent);

            //See if we already have an element with this name and parent in the database
            if (!$entity instanceof AbstractStructuralDBElement) {
                $entity = $this->findOneBy(['name' => $name, 'parent' => $parent]);
            }
            if (null === $entity) {
                $class = $this->getClassName();
                /** @var TEntityClass $entity */
                $entity = new $class;
                $entity->setName($name);
                $entity->setParent($parent);

                $this->setNewEntityToCache($entity);
            }

            $result[] = $entity;
            $parent = $entity;
        }

        return $result;
    }

    private function getNewEntityFromCache(string $name, ?AbstractStructuralDBElement $parent): ?AbstractStructuralDBElement
    {
        //A closed entity manager is not cleared, but gets a new unit of work when it is reset
        $uow = $this->getEntityManager()->getUnitOfWork();
        if ($this->new_entity_cache_uow?->get() !== $uow) {
            $this->new_entity_cache = [];
            $this->new_entity_cache_uow = \WeakReference::create($uow);
        }

        $key = $parent instanceof AbstractStructuralDBElement ? $parent->getFullPath('%->%').'%->%'.$name : $name;
        return $this->new_entity_cache[$key] ?? null;
    }

    private function setNewEntityToCache(AbstractStructuralDBElement $entity): void
    {
        $key = $entity->getFullPath('%->%');
        $this->new_entity_cache[$key] = $entity;
    }

    /**
     * Returns an element of AbstractStructuralDBElements queried from a path separated by $separator, which splits the various levels.
     * An array of the created elements will be returned, with the last element being the deepest element.
     * If no element was found, an empty array will be returned.
     * @return AbstractStructuralDBElement[]
     * @phpstan-return array<int, TEntityClass>
     */
    public function getEntityByPath(string $path, string $separator = '->'): array
    {
        $parent = null;
        $result = [];
        foreach (explode($separator, $path) as $name) {
            $name = trim($name);
            if ('' === $name) {
                continue;
            }

            //See if we already have an element with this name and parent
            $entity = $this->findOneBy(['name' => $name, 'parent' => $parent]);
            if (null === $entity) {
                return [];
            }

            $result[] = $entity;
            $parent = $entity;
        }

        return $result;
    }

    /**
     * Finds the element with the given name for the use with the InfoProvider System
     * The name search is a bit more fuzzy than the normal findByName, because it is case-insensitive.
     * Also, it will try to find the element using the additional names field, of the elements.
     * If multiple elements have this name and none of them can be determined by its additional names or path, null is returned.
     * @param  string  $name
     * @return AbstractStructuralDBElement|null
     * @phpstan-return TEntityClass|null
     */
    public function findForInfoProvider(string $name): ?AbstractStructuralDBElement
    {
        //First try to find the element by name
        $result = $this->findByNameCaseInsensitive($name);

        if (count($result) === 1) {
            return $result[0];
        }

        //If we have no result, try to find the element by alternative names.
        // We use a subquery via the concrete XxxAlternativeName class (resolved from metadata) to avoid a DQL join
        // from the MappedSuperclass perspective, which PHPStan cannot verify statically.
        $result = $this->findByAlternativeName($name);

        if (count($result) >= 1) {
            return $result[0];
        }

        //If the name contains category delimiters like ->, try to find the element by its full path
        if (str_contains($name, '->')) {
            $tmp = $this->getEntityByPath($name, '->');
            if (count($tmp) > 0) {
                return $tmp[count($tmp) - 1];
            }
        }

        //If we find nothing, return null
        return null;
    }

    /**
     * Finds all elements with the given name (case-insensitive), independent of their parent.
     * The best match comes first: the exact spelling before others, then elements on the root level, then the oldest one.
     * @return AbstractStructuralDBElement[]
     * @phpstan-return list<TEntityClass>
     */
    private function findByNameCaseInsensitive(string $name): array
    {
        //No LIKE here, as names can contain its wildcards (e.g. "_")
        $result = $this->createQueryBuilder('e')
            ->where('LOWER(e.name) = LOWER(:name)')
            ->setParameter('name', $name)
            ->getQuery()
            ->getResult();

        $rank = static fn (AbstractStructuralDBElement $e): array => [$e->getName() !== $name, $e->getParent() !== null, $e->getID()];
        usort($result, static fn (AbstractStructuralDBElement $a, AbstractStructuralDBElement $b): int => $rank($a) <=> $rank($b));

        return $result;
    }

    /**
     * Looks up elements of this repository's entity class whose alternative name matches $name (case-insensitive).
     * Returns the ORM result array (may be empty).
     *
     * Uses a DQL subquery via the concrete XxxAlternativeName class resolved from metadata, which lets PHPStan
     * verify the outer query while the subquery entity class is a runtime string (skipped by PHPStan's DQL checker).
     *
     * @return AbstractStructuralDBElement[]
     */
    private function findByAlternativeName(string $name): array
    {
        $em = $this->getEntityManager();
        $entityClass = $this->getEntityName();

        // Resolve which XxxAlternativeName subclass maps to this structural entity class
        $altNameClass = null;
        $altMeta = $em->getClassMetadata(AbstractAlternativeName::class);
        foreach ($altMeta->discriminatorMap as $altClass) {
            $altClassMeta = $em->getClassMetadata($altClass);
            if ($altClassMeta->hasAssociation('element')
                && $altClassMeta->getAssociationTargetClass('element') === $entityClass) {
                $altNameClass = $altClass;
                break;
            }
        }

        if ($altNameClass === null) {
            return [];
        }

        // The entity class is a string variable — PHPStan's DQL analyzer skips variable-class queries,
        // so the IDENTITY(an.element) join is verified only at runtime where the concrete class IS mapped.
        $subDql = $em->createQueryBuilder()
            ->select('IDENTITY(an.element)')
            ->from($altNameClass, 'an')
            ->where('LOWER(an.name) = LOWER(:name)')
            ->getDQL();

        $qb = $this->createQueryBuilder('e');
        $qb->where($qb->expr()->in('e.id', $subDql));
        $qb->setParameter('name', $name);

        return $qb->getQuery()->getResult();
    }

    /**
     * Similar to findForInfoProvider, but will create a new element with the given name if none was found.
     * If multiple elements have this name, the best match is used, instead of creating yet another element with the same name.
     * @param  string  $name
     * @return AbstractStructuralDBElement
     * @phpstan-return TEntityClass
     */
    public function findOrCreateForInfoProvider(string $name): AbstractStructuralDBElement
    {
        $entity = $this->findForInfoProvider($name) ?? $this->findByNameCaseInsensitive($name)[0] ?? null;
        if (null === $entity) {

            //Try to find if we already have an element cached for this name
            $entity = $this->getNewEntityFromCache($name, null);
            if ($entity !== null) {
                return $entity;
            }

            $class = $this->getClassName();
            /** @var TEntityClass $entity */
            $entity = new $class;
            $entity->setName($name);

            //Set the found name to the alternative names, so the entity can be easily renamed later
            $entity->setAlternativeNames([$name]);

            $this->setNewEntityToCache($entity);
        }

        return $entity;
    }
}
