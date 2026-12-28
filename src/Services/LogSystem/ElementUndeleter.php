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

use App\Entity\Base\AbstractDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\Parts\Part;
use App\Exceptions\NoUndeleteDataException;
use App\Repository\LogEntryRepository;
use App\Repository\Parts\TagRepository;
use App\Services\EntitySystem\EntityConfigRegistry;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Doctrine\ORM\Id\AssignedGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\FieldMapping;
use Doctrine\ORM\Mapping\InverseSideMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use ReflectionClass;

/**
 * Restores deleted elements with their old IDs, using the data in the event log.
 */
final readonly class ElementUndeleter
{
    private LogEntryRepository $repo;

    public function __construct(
        private EntityManagerInterface $em,
        private EntityConfigRegistry $entityConfigRegistry,
        private LogDataApplier $dataApplier,
    ) {
        $this->repo = $em->getRepository(AbstractLogEntry::class);
    }

    /**
     * Undeletes the element with the given ID, together with all elements of its collections, that were deleted
     * together with it (e.g. the lots of a part). Call flush() with the returned context to save them.
     *
     * @param class-string<AbstractDBElement> $class
     */
    public function undeleteWithChildren(string $class, int $id): RevertContext
    {
        $context = new RevertContext(true);
        $this->doUndeleteWithChildren($class, $id, $context);

        return $context;
    }

    /**
     * Undeletes the given elements together, even if they need each other. Call flush() with the context to save them.
     *
     * @param  array<array-key, array{class-string<AbstractDBElement>, int}>  $elements The classes and IDs of the elements
     * @return array<array-key, array{class-string<AbstractDBElement>, int}> The elements that could not be undeleted,
     *      because another element they need does not exist anymore
     */
    public function undeleteAll(array $elements, RevertContext $context): array
    {
        //An element can only be created after the ones it needs, so repeat this until there is no progress anymore
        do {
            $count = count($elements);
            foreach ($elements as $key => [$class, $id]) {
                if ($context->getUndeleted($class, $id) === null) {
                    if ($this->isRequiredElementMissing($class, $this->repo->getUndeleteDataForElement($class, $id), $context)) {
                        continue;
                    }
                    $this->doUndeleteWithChildren($class, $id, $context);
                }
                unset($elements[$key]);
            }
        } while ($elements !== [] && count($elements) < $count);

        //Optional associations were left empty, if their target was undeleted later than the element itself
        foreach ($context->getAllUndeleted() as $element) {
            if ($element instanceof Part) {
                $this->dataApplier->useUndeletedTags($element, $context);
            }
            $metadata = $this->em->getClassMetadata($element::class);
            foreach ($this->repo->getUndeleteDataForElement($element::class, $element->getID())->getOldData() as $field => $data) {
                if (is_array($data) && isset($data['@id']) && $metadata->hasAssociation($field) && EntityFieldAccessor::get($element, $field) === null) {
                    $target = $context->getUndeleted($metadata->getAssociationMapping($field)->targetEntity, $data['@id']);
                    if ($target !== null) {
                        EntityFieldAccessor::set($element, $field, $target);
                    }
                }
            }
        }

        return $elements;
    }

    /**
     * Creates the element from the data in the log entry about its deletion. It is neither persisted, nor added to the
     * undeleted elements of the context.
     *
     * @template T of AbstractDBElement
     * @phpstan-param class-string<T> $class
     * @phpstan-return T
     */
    public function createUndeleted(string $class, int $id, ElementDeletedLogEntry $log, RevertContext $context): AbstractDBElement
    {
        //The log only contains the base class for some elements (e.g. attachments), if they were not removed from an element
        if ((new ReflectionClass($class))->isAbstract()) {
            throw new NoUndeleteDataException('The concrete class of the deleted element is unknown');
        }
        if ($context->forSaving && $this->isRequiredElementMissing($class, $log, $context)) {
            throw new NoUndeleteDataException('An element that is needed by the deleted element does not exist anymore');
        }

        $element = new $class();
        $this->dataApplier->apply($element, $log, $context);

        //Set internal ID so the element can be reverted
        EntityFieldAccessor::set($element, 'id', $id);

        //Let database determine when it will be created
        EntityFieldAccessor::set($element, 'addedDate', null);

        return $element;
    }

    /**
     * Adds the undeleted child to the collection of the given element, and sets the element as its owner.
     */
    public function addToCollection(AbstractDBElement $element, string $collection_name, AbstractDBElement $child): void
    {
        $collection = EntityFieldAccessor::get($element, $collection_name);
        if ($collection instanceof Collection) {
            $collection->add($child);
        }

        $mapping = $this->em->getClassMetadata($element::class)->getAssociationMapping($collection_name);
        if ($mapping instanceof InverseSideMapping) {
            EntityFieldAccessor::set($child, $mapping->mappedBy, $element);
        }
    }

    /**
     * Checks if the deleted element can not exist without another element, that does not exist anymore.
     * @param class-string<AbstractDBElement> $class
     */
    public function isRequiredElementMissing(string $class, ElementDeletedLogEntry $log, RevertContext $context): bool
    {
        $metadata = $this->em->getClassMetadata($class);
        foreach ($log->getOldData() as $field => $data) {
            if (!is_array($data) || !isset($data['@id']) || !$metadata->hasAssociation($field)) {
                continue;
            }
            $mapping = $metadata->getAssociationMapping($field);
            if ($mapping instanceof ToOneOwningSideMapping && !$this->dataApplier->isNullableAssociation($class, $mapping)
                && $context->getUndeleted($mapping->targetEntity, $data['@id']) === null
                && $this->em->find($mapping->targetEntity, $data['@id']) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if the deleted element can not be restored, because another element uses its name (or another value that
     * must be unique) now.
     *
     * @param class-string<AbstractDBElement> $class
     */
    public function isUniqueValueInUse(string $class, ElementDeletedLogEntry $log): bool
    {
        $repo = $this->em->getRepository($class);
        $data = $log->getOldData();
        if ($repo instanceof TagRepository) {
            return is_string($data['name'] ?? null) && $repo->findOneByName($data['name']) !== null;
        }

        return array_any($this->em->getClassMetadata($class)->fieldMappings, static fn(FieldMapping $mapping, string $field): bool =>
            $mapping->unique === true && isset($data[$field]) && $repo->findOneBy([$field => $data[$field]]) !== null);
    }

    /**
     * Writes the changes of an undo or revert operation to the database. Undeleted elements get their old IDs back, so
     * that they keep their history.
     */
    public function flush(RevertContext $context): void
    {
        $this->withPersistedElements($context, $this->em->flush(...));
    }

    /**
     * Runs the operation, while the undeleted elements are known to doctrine under their old IDs.
     * @template T
     * @param  callable(): T  $operation
     * @return T
     */
    public function withPersistedElements(RevertContext $context, callable $operation): mixed
    {
        //The database normally generates the IDs of new elements. Doctrine can only be told to use the existing ID of an
        //element by changing the metadata of its class, which has to be reverted afterward
        /** @var array<string, array{ClassMetadata<object>, AbstractIdGenerator, ClassMetadata::GENERATOR_TYPE_*}> $original */
        $original = [];

        try {
            foreach ($context->getAllUndeleted() as $element) {
                $metadata = $this->em->getClassMetadata($element::class);
                if (!isset($original[$metadata->name])) {
                    $original[$metadata->name] = [$metadata, $metadata->idGenerator, $metadata->generatorType];
                    $metadata->setIdGenerator(new AssignedGenerator());
                    $metadata->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_NONE);
                }
            }
            foreach ($context->getAllUndeleted() as $element) {
                $this->em->persist($element);
            }

            return $operation();
        } finally {
            foreach ($original as [$metadata, $generator, $type]) {
                $metadata->setIdGenerator($generator);
                $metadata->setIdGeneratorType($type);
            }
        }
    }

    /**
     * @param class-string<AbstractDBElement> $class
     */
    private function doUndeleteWithChildren(string $class, int $id, RevertContext $context): AbstractDBElement
    {
        $log = $this->repo->getUndeleteDataForElement($class, $id);
        $element = $this->createUndeleted($class, $id, $log, $context);
        $context->addUndeleted($element);

        foreach ($this->repo->getElementsDeletedTogether($log) as $entry) {
            $child_class = $entry->getDeletedElementClass($this->entityConfigRegistry);
            $child_id = $entry->getDeletedElementID();
            if ($context->getUndeleted($child_class, $child_id) !== null || $this->em->find($child_class, $child_id) !== null) {
                continue;
            }
            if ($this->isRequiredElementMissing($child_class, $this->repo->getUndeleteDataForElement($child_class, $child_id), $context)) {
                $context->markElementsSkipped();
                continue;
            }
            $this->addToCollection($element, $entry->getCollectionName(), $this->doUndeleteWithChildren($child_class, $child_id, $context));
        }

        return $element;
    }
}
