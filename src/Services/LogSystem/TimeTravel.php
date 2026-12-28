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
use App\Entity\Attachments\AttachmentType;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\Contracts\TimeStampableInterface;
use App\Entity\Contracts\TimeTravelInterface;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\EntityListeners\HistoryViewFlushGuard;
use App\EventListener\LogSystem\EventLoggerListener;
use App\Exceptions\NoUndeleteDataException;
use App\Repository\LogEntryRepository;
use App\Repository\Parts\TagRepository;
use App\Services\Attachments\AttachmentPathResolver;
use App\Services\EntitySystem\EntityConfigRegistry;
use Brick\Math\BigDecimal;
use DateTime;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Doctrine\ORM\Id\AssignedGenerator;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\FieldMapping;
use Doctrine\ORM\Mapping\InverseSideMapping;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\ORM\Mapping\OneToManyAssociationMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Exception;
use InvalidArgumentException;
use ReflectionClass;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class TimeTravel
{
    /**
     * Collections with elements that do not belong to the reverted element are only reverted up to this size.
     */
    private const MAX_FOREIGN_COLLECTION_SIZE = 10;

    /**
     * The fields of an attachment, which describe its file and must be changed together.
     */
    public const ATTACHMENT_FILE_FIELDS = ['internal_path', 'original_filename', 'external_path'];

    protected LogEntryRepository $repo;

    public function __construct(
        protected EntityManagerInterface $em,
        private readonly EntityConfigRegistry $entityConfigRegistry,
        private readonly HistoryViewFlushGuard $flushGuard,
        private readonly AttachmentPathResolver $attachmentPathResolver,
    ) {
        $this->repo = $em->getRepository(AbstractLogEntry::class);
    }


    /**
     * Parses the timestamp given in the URL of a history view, which is either a unix timestamp or a date string.
     *
     * @throws BadRequestHttpException If the timestamp is invalid or in the future
     */
    public static function parseTimestamp(string $timestamp): DateTime
    {
        try {
            $result = ctype_digit($timestamp) ? (new DateTime())->setTimestamp((int) $timestamp) : new DateTime($timestamp);
        } catch (Exception $e) {
            throw new BadRequestHttpException('The given timestamp is invalid!', $e);
        }

        if ($result > new DateTime('now')) {
            throw new BadRequestHttpException('You can not travel to the future (yet)...');
        }

        return $result;
    }

    /**
     * Undeletes the element with the given ID.
     *
     * @template T of AbstractDBElement
     * @param string $class The class name of the element that should be undeleted
     * @phpstan-param class-string<T> $class
     * @param int    $id    the ID of the element that should be undeleted
     * @phpstan-return T
     */
    public function undeleteEntity(string $class, int $id): AbstractDBElement
    {
        return $this->createUndeleted($class, $id, $this->repo->getUndeleteDataForElement($class, $id), new RevertContext(false));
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
                $this->useUndeletedTags($element, $context);
            }
            $metadata = $this->em->getClassMetadata($element::class);
            foreach ($this->repo->getUndeleteDataForElement($element::class, $element->getID())->getOldData() as $field => $data) {
                if (is_array($data) && isset($data['@id']) && $metadata->hasAssociation($field) && $this->getField($element, $field) === null) {
                    $target = $context->getUndeleted($metadata->getAssociationMapping($field)->targetEntity, $data['@id']);
                    if ($target !== null) {
                        $this->setField($element, $field, $target);
                    }
                }
            }
        }

        return $elements;
    }

    /**
     * Undeletes the element with the given ID, and reverts it to the state it had on the given timestamp.
     * Call flush() with the returned context to save the changes. See revertEntityToTimestamp() for the parameters.
     *
     * @param class-string<AbstractDBElement> $class
     * @param (\Closure(AbstractDBElement): bool) $may_revert
     */
    public function undeleteAndRevertToTimestamp(string $class, int $id, \DateTimeInterface $timestamp, \Closure $may_revert): RevertContext
    {
        $context = new RevertContext(true, $may_revert);
        $element = $this->createUndeleted($class, $id, $this->repo->getUndeleteDataForElement($class, $id), $context);
        $context->addUndeleted($element);
        $this->doRevert($element, $timestamp, $context);

        return $context;
    }

    /**
     * Returns the fields in the given logged data, which refer to an element that does not exist anymore.
     *
     * @param  array<string, mixed>  $data
     * @return string[]
     */
    public function getFieldsWithMissingTarget(AbstractDBElement $element, array $data, RevertContext $context): array
    {
        $metadata = $this->em->getClassMetadata($element::class);

        return array_keys(array_filter($data, function (mixed $value, string $field) use ($metadata, $context): bool {
            if (!is_array($value) || !isset($value['@id']) || !$metadata->hasAssociation($field)) {
                return false;
            }
            $class = $metadata->getAssociationMapping($field)->targetEntity;

            return $context->getUndeleted($class, $value['@id']) === null && $this->em->find($class, $value['@id']) === null;
        }, ARRAY_FILTER_USE_BOTH));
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
     * Undoes the change described by the given log entry. Call flush() with the returned context to save the changes.
     *
     * @param string[] $ignored_fields The fields that should not be changed
     * @param RevertContext $context The context to use, if the edit is undone together with other changes
     */
    public function undoEdit(AbstractDBElement $element, ElementEditedLogEntry $logEntry, array $ignored_fields = [],
        RevertContext $context = new RevertContext(true)): RevertContext
    {
        $this->doApplyEntry($element, $logEntry, $context, $ignored_fields);

        return $context;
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
     * @template T of AbstractDBElement
     * @phpstan-param class-string<T> $class
     * @phpstan-return T
     */
    private function createUndeleted(string $class, int $id, ElementDeletedLogEntry $log, RevertContext $context): AbstractDBElement
    {
        //The log only contains the base class for some elements (e.g. attachments), if they were not removed from an element
        if ((new ReflectionClass($class))->isAbstract()) {
            throw new NoUndeleteDataException('The concrete class of the deleted element is unknown');
        }
        if ($context->forSaving && $this->isRequiredElementMissing($class, $log, $context)) {
            throw new NoUndeleteDataException('An element that is needed by the deleted element does not exist anymore');
        }

        $element = new $class();
        $this->doApplyEntry($element, $log, $context);

        //Set internal ID so the element can be reverted
        $this->setField($element, 'id', $id);

        //Let database determine when it will be created
        $this->setField($element, 'addedDate', null);

        return $element;
    }

    /**
     * Checks if the deleted element can not exist without another element, that does not exist anymore.
     * @param class-string<AbstractDBElement> $class
     */
    private function isRequiredElementMissing(string $class, ElementDeletedLogEntry $log, RevertContext $context): bool
    {
        $metadata = $this->em->getClassMetadata($class);
        foreach ($log->getOldData() as $field => $data) {
            if (!is_array($data) || !isset($data['@id']) || !$metadata->hasAssociation($field)) {
                continue;
            }
            $mapping = $metadata->getAssociationMapping($field);
            if ($mapping instanceof ToOneOwningSideMapping && !$this->isNullableAssociation($class, $mapping)
                && $context->getUndeleted($mapping->targetEntity, $data['@id']) === null
                && $this->em->find($mapping->targetEntity, $data['@id']) === null) {
                return true;
            }
        }

        return false;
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

    /**
     * Adds the undeleted child to the collection of the given element, and sets the element as its owner.
     */
    private function addToCollection(AbstractDBElement $element, string $collection_name, AbstractDBElement $child): void
    {
        $collection = $this->getField($element, $collection_name);
        if ($collection instanceof Collection) {
            $collection->add($child);
        }

        $mapping = $this->em->getClassMetadata($element::class)->getAssociationMapping($collection_name);
        if ($mapping instanceof InverseSideMapping) {
            $this->setField($child, $mapping->mappedBy, $element);
        }
    }

    /**
     * Revert the given element to the state it has on the given timestamp.
     *
     * If the changes are only displayed, nothing can be saved anymore until the entity manager is cleared. Associated
     * elements are reverted too, except for users and groups: They are only reverted, if they are passed as $element
     * directly, as the caller only checks the permissions for that element.
     * If the changes should be saved ($may_revert is given), only elements that belong to the given element (e.g. the lots
     * of a part) are reverted with it, but never independent elements used by others too (e.g. its category).
     *
     * @param (\Closure(AbstractDBElement): bool)|null $may_revert Decides whether an associated element may be reverted
     * (or removed) too. This does not apply to $element itself, which the caller has to check. If null, all associated
     * elements are reverted, which is only safe if the changes are not written to the database.
     *
     * @return RevertContext Must be passed to flush(), if the changes should be written to the database
     * @throws Exception
     */
    public function revertEntityToTimestamp(AbstractDBElement $element, \DateTimeInterface $timestamp, ?\Closure $may_revert = null): RevertContext
    {
        $context = new RevertContext($may_revert !== null, $may_revert);
        if (!$context->forSaving) {
            $this->flushGuard->activate();
        }
        $this->doRevert($element, $timestamp, $context);

        return $context;
    }

    /**
     * @throws Exception
     */
    private function doRevert(AbstractDBElement $element, \DateTimeInterface $timestamp, RevertContext $context): void
    {
        if (!$element instanceof TimeStampableInterface) {
            throw new InvalidArgumentException('$element must have a Timestamp!');
        }

        if ($timestamp > new DateTime('now')) {
            throw new InvalidArgumentException('You can not travel to the future (yet)...');
        }

        //An element can be reached via multiple associations, but must only be reverted once
        if (!$context->markReverted($element)) {
            return;
        }

        $history = $this->repo->getTimetravelDataForElement($element, $timestamp);

        foreach ($history as $logEntry) {
            if ($logEntry instanceof ElementEditedLogEntry) {
                $this->doApplyEntry($element, $logEntry, $context);
            }
            if ($logEntry instanceof CollectionElementDeleted) {
                $this->revertCollectionDeletion($element, $logEntry, $timestamp, $context);
            }
        }

        //The tags are the owning side of their association, so they are not reverted below. As renaming a tag does not
        //change the parts, their history does not contain the old names, which are taken from the tags' history instead
        if ($element instanceof Part && !$context->forSaving) {
            $this->revertTagsToTimestamp($element, $timestamp, $context);
        }

        // Revert any of the associated elements
        $metadata = $this->em->getClassMetadata($element::class);
        $associations = $metadata->getAssociationMappings();
        foreach ($associations as $field => $mapping) {
            if (
                ($element instanceof AbstractStructuralDBElement && ('parts' === $field || 'children' === $field))
                || ($element instanceof AttachmentType && 'attachments' === $field)
                //Elements without a history (e.g. API tokens, alternative names or reservations) can not be reverted
                || !$this->hasHistory($mapping['targetEntity'])
            ) {
                continue;
            }

            //Never revert users and groups via an association (e.g. the owner of a storage location), as this would allow
            //to restore revoked permissions without having any permission on users or groups (GHSA-9mm5-qx45-47h4)
            if (is_a($mapping['targetEntity'], User::class, true) || is_a($mapping['targetEntity'], Group::class, true)) {
                continue;
            }

            //Revert many-to-one association (one element in property)
            if (
                ClassMetadata::MANY_TO_ONE === $mapping['type']
                || ClassMetadata::ONE_TO_ONE === $mapping['type']
            ) {
                $target_element = $this->getField($element, $field);
                if (null !== $target_element && !$context->forSaving && $element->getLastModified() > $timestamp) {
                    $this->doRevert($target_element, $timestamp, $context);
                }
            } elseif ( //Revert *_TO_MANY associations (collection properties)
                (ClassMetadata::MANY_TO_MANY === $mapping['type']
                    || ClassMetadata::ONE_TO_MANY === $mapping['type'])
                && !$mapping['isOwningSide']
            ) {
                //Changes of elements that do not belong to this one (e.g. the BOM entries using a part) do not modify it
                if ($element->getLastModified() >= $timestamp || (!$context->forSaving && !$this->isOwnedCollection($mapping))) {
                    $this->revertCollection($element, $mapping, $timestamp, $context);
                }
            }
        }
    }

    /**
     * Undeletes an element that was removed from a collection of the given element after the given timestamp.
     */
    private function revertCollectionDeletion(AbstractDBElement $element, CollectionElementDeleted $logEntry, \DateTimeInterface $timestamp, RevertContext $context): void
    {
        $collection_name = $logEntry->getCollectionName();
        //Elements that do not belong to the element (e.g. the BOM entries using a part) are only restored for display
        if (!$this->isOwnedCollection($this->em->getClassMetadata($element::class)->getAssociationMapping($collection_name))
            && ($context->forSaving || count($this->getField($element, $collection_name)) > self::MAX_FOREIGN_COLLECTION_SIZE)) {
            return;
        }

        $class = $logEntry->getDeletedElementClass($this->entityConfigRegistry);
        $id = $logEntry->getDeletedElementID();

        //The element could have been deleted multiple times, or was already undeleted by a user
        if ($context->getUndeleted($class, $id) !== null || $this->em->find($class, $id) !== null) {
            return;
        }

        $log = $this->repo->getUndeleteDataForElement($class, $id);
        if ($this->isRequiredElementMissing($class, $log, $context)) {
            $context->markElementsSkipped();
            return;
        }

        $undeleted = $this->createUndeleted($class, $id, $log, $context);
        if (!$this->repo->getElementExistedAtTimestamp($undeleted, $timestamp)) {
            return;
        }

        $context->addUndeleted($undeleted);
        $this->addToCollection($element, $collection_name, $undeleted);
        $this->doRevert($undeleted, $timestamp, $context);
    }

    /**
     * Reverts all elements in the given collection of the element, and removes the ones, which did not exist at the
     * timestamp.
     */
    private function revertCollection(AbstractDBElement $element, AssociationMapping $mapping, \DateTimeInterface $timestamp, RevertContext $context): void
    {
        $collection = $this->getField($element, $mapping->fieldName);
        if (!is_countable($collection) || !is_iterable($collection)) {
            return;
        }

        //Elements that belong to the element (e.g. the lots of a part) are always reverted. Others (e.g. the BOM entries
        //using a part) are only reverted for display, and only if there are few of them
        $owned = $this->isOwnedCollection($mapping);
        if (!$owned && $context->forSaving) {
            return;
        }
        if (!$owned && count($collection) > self::MAX_FOREIGN_COLLECTION_SIZE) {
            $context->markCollectionKept($element, $mapping->fieldName);
            //Show either the old or the current state, but not a mixture of them
            foreach ($context->getAllUndeleted() as $undeleted) {
                if ($collection instanceof Collection) {
                    $collection->removeElement($undeleted);
                }
            }
            return;
        }

        $elements = $collection instanceof Collection ? $collection->toArray() : [...$collection];
        $ids = array_values(array_filter(array_map(static fn(AbstractDBElement $e): ?int => $e->getID(), $elements),
            static fn(?int $id): bool => $id !== null));
        $changed = array_flip($this->repo->getIDsChangedSince(LogTargetType::fromElementClass($mapping->targetEntity), $ids, $timestamp));

        foreach ($elements as $target_element) {
            //Skip unchanged elements, to not query the history of each element of a large collection. Changes of nested
            //elements (e.g. the prices of an orderdetail) are only visible in the last modification date
            if (!isset($changed[$target_element->getID()]) && $target_element instanceof TimeStampableInterface
                && $target_element->getLastModified() !== null && $target_element->getLastModified() < $timestamp) {
                continue;
            }

            if (!$context->mayRevert($target_element)) {
                continue;
            }

            //Remove the element from collection, if it did not exist at $timestamp
            if ($collection instanceof Collection && !$this->repo->getElementExistedAtTimestamp($target_element, $timestamp)) {
                $collection->removeElement($target_element);
                $context->addRemoved($target_element);
                continue;
            }

            $this->doRevert($target_element, $timestamp, $context);
        }
    }

    /**
     * Checks if the elements of the collection belong to the element with the collection, and can not exist without it.
     */
    private function isOwnedCollection(AssociationMapping $mapping): bool
    {
        return $mapping instanceof OneToManyAssociationMapping && $mapping->orphanRemoval;
    }

    /**
     * Checks if a history is recorded for elements of the given class, so that they can be reverted.
     * @param class-string $class
     */
    private function hasHistory(string $class): bool
    {
        if (!is_a($class, AbstractDBElement::class, true) || !is_a($class, TimeStampableInterface::class, true)) {
            return false;
        }

        try {
            LogTargetType::fromElementClass($class);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Reverts the names (and the other properties) of the tags of the given part to the given timestamp.
     *
     * The tags restored from the part's history by their names (see applyEntry()) are new objects, if the part does not
     * have them anymore. They are replaced with the existing tag of that name, so that its history is applied, too.
     *
     * @throws Exception
     */
    private function revertTagsToTimestamp(Part $part, \DateTimeInterface $timestamp, RevertContext $context): void
    {
        /** @var TagRepository $tagRepo */
        $tagRepo = $this->em->getRepository(Tag::class);
        $tags = $part->getTagEntities();

        foreach ($tags->toArray() as $tag) {
            if ($tag->getID() === null) {
                $existing = $tagRepo->findOneByName($tag->getName());
                if ($existing === null) {
                    continue;
                }
                $tags->removeElement($tag);
                if (!$tags->contains($existing)) {
                    $tags->add($existing);
                }
                $tag = $existing;
            }

            $this->doRevert($tag, $timestamp, $context);
        }
    }

    /**
     * This function decodes the array which is created during the json_encode of a datetime object and returns a DateTime object.
     * @param  array  $input
     * @return \DateTimeInterface
     * @throws Exception
     */
    private function dateTimeDecode(?array $input, string $doctrineType): ?\DateTimeInterface
    {
        //Allow null values
        if ($input === null) {
            return null;
        }

        //Mutable types
        if (in_array($doctrineType, [Types::DATETIME_MUTABLE, Types::DATE_MUTABLE], true)) {
            return new \DateTime($input['date'], new \DateTimeZone($input['timezone']));
        }
        //Immutable types
        if (in_array($doctrineType, [Types::DATETIME_IMMUTABLE, Types::DATE_IMMUTABLE], true)) {
            return new \DateTimeImmutable($input['date'], new \DateTimeZone($input['timezone']));
        }

        throw new InvalidArgumentException('The given doctrine type is not a datetime type!');
    }

    /**
     * Apply the changeset in the given LogEntry to the element.
     *
     * @throws MappingException
     */
    public function applyEntry(AbstractDBElement $element, TimeTravelInterface $logEntry): void
    {
        $this->doApplyEntry($element, $logEntry, new RevertContext(false));
    }

    /**
     * Checks if the given logged value was shortened. Part-DB versions before 3.0 did this with all long texts.
     */
    private function isShortened(mixed $data): bool
    {
        return is_string($data) && str_ends_with($data, '...')
            && mb_strwidth($data) <= EventLoggerListener::MAX_STRING_LENGTH
            //Wide characters can leave one column unused
            && mb_strwidth($data) >= EventLoggerListener::MAX_STRING_LENGTH - 1;
    }

    /**
     * @param string[] $ignored_fields
     * @throws MappingException
     */
    private function doApplyEntry(AbstractDBElement $element, TimeTravelInterface $logEntry, RevertContext $context, array $ignored_fields = []): void
    {
        //Skip if this does not provide any info...
        if (!$logEntry->hasOldDataInformation()) {
            return;
        }
        if (!$element instanceof TimeStampableInterface) {
            return;
        }
        $metadata = $this->em->getClassMetadata($element::class);
        $old_data = $logEntry->getOldData();

        $original_file = null;
        if ($context->forSaving && $element instanceof Attachment && $logEntry instanceof ElementEditedLogEntry
            && array_key_exists('internal_path', $old_data) && !in_array('internal_path', $ignored_fields, true)) {
            $original_file = $context->rememberOriginalFile($element, array_combine(self::ATTACHMENT_FILE_FIELDS,
                array_map(fn(string $field): ?string => $this->getField($element, $field), self::ATTACHMENT_FILE_FIELDS)));
        }

        foreach ($old_data as $field => $data) {
            if (in_array($field, $ignored_fields, true)) {
                continue;
            }

            if ($this->isShortened($data)) {
                $context->markIncomplete();
                //Never overwrite the complete text of an existing element with a shortened one
                if ($context->forSaving && !$logEntry instanceof ElementDeletedLogEntry) {
                    continue;
                }
            }

            // Restore alternative names: new format is an array of name strings; old format was a CSV string
            if ($field === 'alternative_names' && $element instanceof AbstractStructuralDBElement) {
                if (is_array($data)) {
                    $element->setAlternativeNames($data);
                } elseif (is_string($data)) {
                    $names = array_values(array_filter(array_map('trim', explode(',', $data)), static fn(string $n): bool => $n !== ''));
                    $element->setAlternativeNames($names);
                }
                continue;
            }

            // Restore tags: they are logged as a comma separated list of their names, as they were a field of the part
            if ($field === 'tags' && $element instanceof Part && is_string($data)) {
                $element->setTags($data);
                $this->useUndeletedTags($element, $context);
                continue;
            }

            //We use the fieldMappings property directly instead of the hasField method, as we do not want to match the embedded field itself
            //The sub fields are handled in the setField method
            if (isset($metadata->fieldMappings[$field])) {
                //We need to convert the string to a BigDecimal first
                if ($data !== null && !$data instanceof BigDecimal && ('big_decimal' === $metadata->getFieldMapping($field)->type)) {
                    $data = is_float($data) ? BigDecimal::fromFloatShortest($data) : BigDecimal::of($data);
                }

                if (!$data instanceof \DateTimeInterface
                    && (in_array($metadata->getFieldMapping($field)->type,
                        [
                            Types::DATETIME_MUTABLE,
                            Types::DATETIME_IMMUTABLE,
                            Types::DATE_MUTABLE,
                            Types::DATE_IMMUTABLE,
                        ], true))) {
                    $data = $this->dateTimeDecode($data, $metadata->getFieldMapping($field)->type);
                }

                $this->setField($element, $field, $data);
            }
            if ($metadata->hasAssociation($field)) {
                $mapping = $metadata->getAssociationMapping($field);
                $target_class = $mapping['targetEntity'];
                //Try to extract the old ID:
                if (is_array($data) && isset($data['@id'])) {
                    $entity = $context->getUndeleted($target_class, $data['@id']) ?? $this->em->find($target_class, $data['@id']);
                    //If the old element does not exist anymore, the association is cleared. If this is not possible, use a
                    //reference, as the element could be restored later
                    if ($entity === null && !$this->isNullableAssociation($element::class, $mapping)) {
                        $entity = $this->em->getReference($target_class, $data['@id']);
                    }
                    $this->setField($element, $field, $entity);
                } elseif ($data === null && $this->isNullableAssociation($element::class, $mapping)) {
                    $this->setField($element, $field, null);
                }
            }
        }

        if ($original_file !== null && $element instanceof Attachment) {
            $keep_file = $this->wouldLoseFile($original_file['internal_path'], $element->getInternalPath());
            foreach ($keep_file ? $original_file : [] as $field => $value) {
                $this->setField($element, $field, $value);
            }
            $context->setFileKept($element, $keep_file);
        }

        $this->setField($element, 'lastModified', $logEntry->getTimestamp());
    }

    /**
     * Checks if an attachment would have no file anymore, if its path is changed back. The old file was normally deleted
     * when it was replaced (or moved), and changing the path would delete the current file too.
     */
    public function wouldLoseFile(?string $current_path, ?string $old_path): bool
    {
        $exists = fn(?string $path): bool => is_file($this->attachmentPathResolver->placeholderToRealPath($path) ?? '');

        return $old_path !== null && !$exists($old_path) && $exists($current_path);
    }

    /**
     * Assigning a tag by its name creates a new one, if there is none in the database. If the tag is undeleted in the
     * same operation, use that one instead.
     */
    private function useUndeletedTags(Part $part, RevertContext $context): void
    {
        $undeleted = [];
        foreach ($context->getAllUndeleted() as $element) {
            if ($element instanceof Tag) {
                $undeleted[$element->getNameKey()] = $element;
            }
        }
        if ($undeleted === []) {
            return;
        }

        /** @var TagRepository $repo */
        $repo = $this->em->getRepository(Tag::class);
        foreach ($part->getTagEntities()->toArray() as $tag) {
            if (!$tag->isCreatedForAssignment()) {
                continue;
            }
            //The IDs of new tags are not generated while tags are undeleted, so existing ones must be resolved here, too
            $replacement = $undeleted[$tag->getNameKey()] ?? $repo->findOneByName($tag->getName());
            if ($replacement !== null) {
                $part->getTagEntities()->removeElement($tag);
                $part->getTagEntities()->add($replacement);
            }
        }
    }

    /**
     * Checks if the given association is stored in elements of the given class, and can be empty.
     * @param class-string<AbstractDBElement> $class
     */
    private function isNullableAssociation(string $class, AssociationMapping $mapping): bool
    {
        if (!$mapping instanceof ToOneOwningSideMapping) {
            return false;
        }

        foreach ($mapping->joinColumns as $joinColumn) {
            if ($joinColumn->nullable === false) {
                return false;
            }
        }

        return (new ReflectionClass($class))->getProperty($mapping->fieldName)->getType()?->allowsNull() ?? true;
    }

    protected function getField(AbstractDBElement $element, string $field): mixed
    {
        $reflection = new ReflectionClass($element::class);
        $property = $reflection->getProperty($field);

        return $property->getValue($element);
    }

    /**
     * @param mixed $new_value The value to set. For enums, this can also be the backing value
     */
    protected function setField(AbstractDBElement $element, string $field, mixed $new_value): void
    {
        //If the field name contains a dot, it is a embeddedable object and we need to split the field name
        if (str_contains($field, '.')) {
            [$embedded, $embedded_field] = explode('.', $field);

            $elementClass = new ReflectionClass($element::class);
            $property = $elementClass->getProperty($embedded);
            $embeddedClass = $property->getValue($element);

            $embeddedReflection = new ReflectionClass($embeddedClass::class);
            $property = $embeddedReflection->getProperty($embedded_field);
            $target_element = $embeddedClass;
        } else {
            $reflection = new ReflectionClass($element::class);
            $property = $reflection->getProperty($field);
            $target_element = $element;
        }

        //Check if the property is an BackedEnum, then convert the int or float value to an enum instance
        if ((is_string($new_value) || is_int($new_value))
            && $property->getType() instanceof \ReflectionNamedType
            && is_a($property->getType()->getName(), \BackedEnum::class, true)) {
            /** @phpstan-var class-string<\BackedEnum> $enum_class */
            $enum_class = $property->getType()->getName();
            $new_value = $enum_class::from($new_value);
        }

        $property->setValue($target_element, $new_value);
    }
}
