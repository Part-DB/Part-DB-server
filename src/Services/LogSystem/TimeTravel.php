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
use App\Entity\Contracts\TimeTravelInterface;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use App\Repository\LogEntryRepository;
use App\Repository\Parts\TagRepository;
use App\Services\EntitySystem\EntityConfigRegistry;
use Brick\Math\BigDecimal;
use DateTime;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Exception;
use InvalidArgumentException;
use ReflectionClass;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class TimeTravel
{
    protected LogEntryRepository $repo;

    public function __construct(
        protected EntityManagerInterface $em,
        private readonly EntityConfigRegistry $entityConfigRegistry,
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
        $log = $this->repo->getUndeleteDataForElement($class, $id);
        $element = new $class();
        $this->applyEntry($element, $log);

        //Set internal ID so the element can be reverted
        $this->setField($element, 'id', $id);

        //Let database determine when it will be created
        $this->setField($element, 'addedDate', null);

        return $element;
    }

    /**
     * Revert the given element to the state it has on the given timestamp.
     *
     * Associated elements are reverted too, except for users and groups: They are only reverted, if they are passed as
     * $element directly, as the caller only checks the permissions for that element.
     *
     * @param AbstractDBElement[] $reverted_elements The elements which were already reverted
     * @param (\Closure(AbstractDBElement): bool)|null $may_revert Decides whether an associated element may be reverted
     * (or removed) too. This does not apply to $element itself, which the caller has to check. If null, all associated
     * elements are reverted, which is only safe if the changes are not written to the database.
     *
     * @throws Exception
     */
    public function revertEntityToTimestamp(AbstractDBElement $element, \DateTimeInterface $timestamp, array $reverted_elements = [], ?\Closure $may_revert = null): void
    {
        if (!$element instanceof TimeStampableInterface) {
            throw new InvalidArgumentException('$element must have a Timestamp!');
        }

        if ($timestamp > new DateTime('now')) {
            throw new InvalidArgumentException('You can not travel to the future (yet)...');
        }

        //Skip this process if already were reverted...
        if (in_array($element, $reverted_elements, true)) {
            return;
        }
        $reverted_elements[] = $element;

        $history = $this->repo->getTimetravelDataForElement($element, $timestamp);

        /*
        if (!$this->repo->getElementExistedAtTimestamp($element, $timestamp)) {
            $element = null;
            return;
        }*/

        foreach ($history as $logEntry) {
            if ($logEntry instanceof ElementEditedLogEntry) {
                $this->applyEntry($element, $logEntry);
            }
            if ($logEntry instanceof CollectionElementDeleted) {
                //Undelete element and add it to collection again
                $undeleted = $this->undeleteEntity(
                    $logEntry->getDeletedElementClass($this->entityConfigRegistry),
                    $logEntry->getDeletedElementID()
                );
                if ($this->repo->getElementExistedAtTimestamp($undeleted, $timestamp)) {
                    $this->revertEntityToTimestamp($undeleted, $timestamp, $reverted_elements, $may_revert);
                    $collection = $this->getField($element, $logEntry->getCollectionName());
                    if ($collection instanceof Collection) {
                        $collection->add($undeleted);
                    }
                }
            }
        }

        //The tags are the owning side of their association, so they are not reverted below. As renaming a tag does not
        //change the parts, their history does not contain the old names, which are taken from the tags' history instead
        if ($element instanceof Part) {
            $this->revertTagsToTimestamp($element, $timestamp, $reverted_elements, $may_revert);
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
                if (null !== $target_element && $element->getLastModified() > $timestamp
                    && ($may_revert === null || $may_revert($target_element))) {
                    $this->revertEntityToTimestamp($target_element, $timestamp, $reverted_elements, $may_revert);
                }
            } elseif ( //Revert *_TO_MANY associations (collection properties)
                (ClassMetadata::MANY_TO_MANY === $mapping['type']
                    || ClassMetadata::ONE_TO_MANY === $mapping['type'])
                && !$mapping['isOwningSide']
            ) {
                $target_elements = $this->getField($element, $field);
                if (null === $target_elements || (is_countable($target_elements) ? count($target_elements) : 0) > 10) {
                    continue;
                }
                foreach ($target_elements as $target_element) {
                    if (null !== $target_element && $element->getLastModified() >= $timestamp
                        && ($may_revert === null || $may_revert($target_element))) {
                        //Remove the element from collection, if it did not exist at $timestamp
                        if (!$this->repo->getElementExistedAtTimestamp(
                                $target_element,
                                $timestamp
                            ) && $target_elements instanceof Collection) {
                            $target_elements->removeElement($target_element);
                        }
                        $this->revertEntityToTimestamp($target_element, $timestamp, $reverted_elements, $may_revert);
                    }
                }
            }
        }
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
     * @param AbstractDBElement[] $reverted_elements
     * @param (\Closure(AbstractDBElement): bool)|null $may_revert
     * @throws Exception
     */
    private function revertTagsToTimestamp(Part $part, \DateTimeInterface $timestamp, array $reverted_elements, ?\Closure $may_revert): void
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

            if ($may_revert === null || $may_revert($tag)) {
                $this->revertEntityToTimestamp($tag, $timestamp, $reverted_elements, $may_revert);
            }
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
        //Skip if this does not provide any info...
        if (!$logEntry->hasOldDataInformation()) {
            return;
        }
        if (!$element instanceof TimeStampableInterface) {
            return;
        }
        $metadata = $this->em->getClassMetadata($element::class);
        $old_data = $logEntry->getOldData();

        foreach ($old_data as $field => $data) {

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
                    $entity = $this->em->find($target_class, $data['@id']);
                    //If the old element does not exist anymore, the association is cleared. If this is not possible, use a
                    //reference, as the element could be restored later
                    if ($entity === null && !$this->isNullableAssociation($element, $mapping)) {
                        $entity = $this->em->getReference($target_class, $data['@id']);
                    }
                    $this->setField($element, $field, $entity);
                } elseif ($data === null && $this->isNullableAssociation($element, $mapping)) {
                    $this->setField($element, $field, null);
                }
            }
        }

        $this->setField($element, 'lastModified', $logEntry->getTimestamp());
    }

    /**
     * Checks if the given association is stored in the given element, and can be empty.
     */
    private function isNullableAssociation(AbstractDBElement $element, AssociationMapping $mapping): bool
    {
        if (!$mapping instanceof ToOneOwningSideMapping) {
            return false;
        }

        foreach ($mapping->joinColumns as $joinColumn) {
            if ($joinColumn->nullable === false) {
                return false;
            }
        }

        return (new ReflectionClass($element::class))->getProperty($mapping->fieldName)->getType()?->allowsNull() ?? true;
    }

    protected function getField(AbstractDBElement $element, string $field): mixed
    {
        $reflection = new ReflectionClass($element::class);
        $property = $reflection->getProperty($field);

        return $property->getValue($element);
    }

    /**
     * @param int|null|object $new_value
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
