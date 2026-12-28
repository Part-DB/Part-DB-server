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

use App\Entity\Attachments\AttachmentType;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\Contracts\TimeStampableInterface;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\EntityListeners\HistoryViewFlushGuard;
use App\Repository\LogEntryRepository;
use App\Repository\Parts\TagRepository;
use App\Services\EntitySystem\EntityConfigRegistry;
use DateTime;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\OneToManyAssociationMapping;
use Exception;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Reverts elements (and the ones associated with them) to the state they had at a given time.
 */
class TimeTravel
{
    /**
     * Collections with elements that do not belong to the reverted element are only reverted up to this size.
     */
    private const MAX_FOREIGN_COLLECTION_SIZE = 10;

    private readonly LogEntryRepository $repo;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EntityConfigRegistry $entityConfigRegistry,
        private readonly HistoryViewFlushGuard $flushGuard,
        private readonly LogDataApplier $dataApplier,
        private readonly ElementUndeleter $undeleter,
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
     * @return RevertContext Must be passed to ElementUndeleter::flush(), if the changes should be written to the database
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
     * Undeletes the element with the given ID, and reverts it to the state it had on the given timestamp.
     * Call ElementUndeleter::flush() with the returned context to save the changes. See revertEntityToTimestamp() for
     * the parameters.
     *
     * @param class-string<AbstractDBElement> $class
     * @param (\Closure(AbstractDBElement): bool) $may_revert
     */
    public function undeleteAndRevertToTimestamp(string $class, int $id, \DateTimeInterface $timestamp, \Closure $may_revert): RevertContext
    {
        $context = new RevertContext(true, $may_revert);
        $element = $this->undeleter->createUndeleted($class, $id, $this->repo->getUndeleteDataForElement($class, $id), $context);
        $context->addUndeleted($element);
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
                $this->dataApplier->apply($element, $logEntry, $context);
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
                $target_element = EntityFieldAccessor::get($element, $field);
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
            && ($context->forSaving || count(EntityFieldAccessor::get($element, $collection_name)) > self::MAX_FOREIGN_COLLECTION_SIZE)) {
            return;
        }

        $class = $logEntry->getDeletedElementClass($this->entityConfigRegistry);
        $id = $logEntry->getDeletedElementID();

        //The element could have been deleted multiple times, or was already undeleted by a user
        if ($context->getUndeleted($class, $id) !== null || $this->em->find($class, $id) !== null) {
            return;
        }

        $log = $this->repo->getUndeleteDataForElement($class, $id);
        if ($this->undeleter->isRequiredElementMissing($class, $log, $context)) {
            $context->markElementsSkipped();
            return;
        }

        $undeleted = $this->undeleter->createUndeleted($class, $id, $log, $context);
        if (!$this->repo->getElementExistedAtTimestamp($undeleted, $timestamp)) {
            return;
        }

        $context->addUndeleted($undeleted);
        $this->undeleter->addToCollection($element, $collection_name, $undeleted);
        $this->doRevert($undeleted, $timestamp, $context);
    }

    /**
     * Reverts all elements in the given collection of the element, and removes the ones, which did not exist at the
     * timestamp.
     */
    private function revertCollection(AbstractDBElement $element, AssociationMapping $mapping, \DateTimeInterface $timestamp, RevertContext $context): void
    {
        $collection = EntityFieldAccessor::get($element, $mapping->fieldName);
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
     * The tags restored from the part's history by their names (see LogDataApplier::apply()) are new objects, if the part does not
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
}
