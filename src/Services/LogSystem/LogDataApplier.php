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
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\Contracts\TimeStampableInterface;
use App\Entity\Contracts\TimeTravelInterface;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\EventListener\LogSystem\EventLoggerListener;
use App\Repository\Parts\TagRepository;
use App\Services\Attachments\AttachmentPathResolver;
use Brick\Math\BigDecimal;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Exception;
use InvalidArgumentException;
use ReflectionClass;

/**
 * Writes the old values, which are saved in a log entry, back to an element.
 * @see \App\Tests\Services\LogSystem\TimeTravelTest
 */
final readonly class LogDataApplier
{
    /**
     * The fields of an attachment, which describe its file and must be changed together.
     */
    public const ATTACHMENT_FILE_FIELDS = ['internal_path', 'original_filename', 'external_path'];

    public function __construct(
        private EntityManagerInterface $em,
        private AttachmentPathResolver $attachmentPathResolver,
    ) {
    }

    /**
     * Undoes the change described by the given log entry. Call ElementUndeleter::flush() with the returned context to
     * save the changes.
     *
     * @param string[] $ignored_fields The fields that should not be changed
     * @param RevertContext $context The context to use, if the edit is undone together with other changes
     */
    public function undoEdit(AbstractDBElement $element, ElementEditedLogEntry $logEntry, array $ignored_fields = [],
        RevertContext $context = new RevertContext(true)): RevertContext
    {
        $this->apply($element, $logEntry, $context, $ignored_fields);

        return $context;
    }

    /**
     * Writes the old data of the log entry to the element, without saving it.
     *
     * @param string[] $ignored_fields The fields that should not be changed
     * @throws MappingException
     */
    public function apply(AbstractDBElement $element, TimeTravelInterface $logEntry, RevertContext $context, array $ignored_fields = []): void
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
                array_map(fn(string $field): ?string => EntityFieldAccessor::get($element, $field), self::ATTACHMENT_FILE_FIELDS)));
        }

        foreach ($old_data as $field => $data) {
            if (in_array($field, $ignored_fields, true)) {
                continue;
            }

            if (!$logEntry->isOldDataComplete() && $this->isShortened($data)) {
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

                EntityFieldAccessor::set($element, $field, $data);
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
                    EntityFieldAccessor::set($element, $field, $entity);
                } elseif ($data === null && $this->isNullableAssociation($element::class, $mapping)) {
                    EntityFieldAccessor::set($element, $field, null);
                }
            }
        }

        if ($original_file !== null && $element instanceof Attachment) {
            $keep_file = $this->wouldLoseFile($original_file['internal_path'], $element->getInternalPath());
            foreach ($keep_file ? $original_file : [] as $field => $value) {
                EntityFieldAccessor::set($element, $field, $value);
            }
            $context->setFileKept($element, $keep_file);
        }

        EntityFieldAccessor::set($element, 'lastModified', $logEntry->getTimestamp());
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
    public function useUndeletedTags(Part $part, RevertContext $context): void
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
     * Checks if the given logged value looks like one that was shortened. Part-DB versions before 3.0 did this with all long texts,
     * so it is only used for entries that are not known to be complete.
     */
    private function isShortened(mixed $data): bool
    {
        return is_string($data) && str_ends_with($data, '...')
            && mb_strwidth($data) <= EventLoggerListener::MAX_STRING_LENGTH
            //Wide characters can leave one column unused
            && mb_strwidth($data) >= EventLoggerListener::MAX_STRING_LENGTH - 1;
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
     * Checks if the given association is stored in elements of the given class, and can be empty.
     * @param class-string<AbstractDBElement> $class
     */
    public function isNullableAssociation(string $class, AssociationMapping $mapping): bool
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
}
