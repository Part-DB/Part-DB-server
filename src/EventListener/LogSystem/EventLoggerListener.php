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

namespace App\EventListener\LogSystem;

use App\Entity\Attachments\Attachment;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\OAuthToken;
use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartAssociation;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\Tag;
use App\EntityListeners\TagAssignmentListener;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\AlternativeNameChangeDetector;
use App\Services\LogSystem\EventCommentHelper;
use App\Services\LogSystem\EventLogger;
use App\Services\LogSystem\EventUndoHelper;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use App\Settings\SystemSettings\HistorySettings;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * This event subscriber writes to the event log when entities are changed, removed, created.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postFlush)]
class EventLoggerListener
{
    /**
     * @var array The given fields will not be saved, because they contain sensitive information
     */
    protected const FIELD_BLACKLIST = [
        User::class => ['password', 'need_pw_change', 'googleAuthenticatorSecret', 'backupCodes', 'trustedDeviceCookieVersion', 'pw_reset_token', 'backupCodesGenerationDate'],
    ];

    /**
     * @var array<class-string, string[]> If elements of the given class are deleted, a log for the given fields will be triggered
     */
    protected const TRIGGER_ASSOCIATION_LOG_WHITELIST = [
        PartLot::class => ['part'],
        Orderdetail::class => ['part'],
        Pricedetail::class => ['orderdetail'],
        Attachment::class => ['element'],
        AbstractParameter::class => ['element'],
        ProjectBOMEntry::class => ['project', 'part'],
        PartAssociation::class => ['owner', 'other'],
    ];

    /**
     * New values are shortened to this length. They are only used to display the changes, so they do not have to be
     * complete, unlike the old values, which are needed to undo a change.
     */
    public const MAX_STRING_LENGTH = 2000;

    public function __construct(
        protected EventLogger $logger,
        protected SerializerInterface $serializer,
        protected EventCommentHelper $eventCommentHelper,
        private readonly HistorySettings $settings,
        protected PropertyAccessorInterface $propertyAccessor,
        protected EventUndoHelper $eventUndoHelper,
        private readonly AlternativeNameChangeDetector $alternativeNameChangeDetector,
    ) {
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();

        /*
         * Log changes and deletions of entites.
         * We can not log persist here, because the entities do not have IDs yet...
         */

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($this->validEntity($entity)) {
                $this->logElementEdited($entity, $em);
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($this->validEntity($entity)) {
                $this->logElementDeleted($entity, $em);
            }
        }

        //Alternative names have no log entries of their own
        foreach ($this->alternativeNameChangeDetector->getChanges($uow) as ['element' => $element, 'old' => $old, 'new' => $new]) {
            if ($this->validEntity($element)) {
                $this->logAlternativeNamesChanged($element, $old, $new);
            }
        }

        /* Do not call $uow->computeChangeSets() in this function, only individual entities should be computed!
         * Otherwise we will run into very strange issues, that some entity changes are no longer updated!
         * This is almost impossible to debug, because it only happens in some cases, and it looks very unrelated to
         * this code (which caused the problem and which took me very long time to find out).
         * So just do not call $uow->computeChangeSets() here ever, even if it is tempting!!
         * If you need to log something from inside here, just call logFromOnFlush() instead of the normal log() function.
         */
    }

    public function postPersist(LifecycleEventArgs $args): void
    {
        //Create a log entry, we have to do this post persist, because we have to know the ID

        /** @var AbstractDBElement $entity */
        $entity = $args->getObject();
        if ($this->validEntity($entity)) {
            $log = new ElementCreatedLogEntry($entity);
            $this->addUserInput($log);

            $this->logger->log($log);
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        // If we have added any ElementCreatedLogEntries added in postPersist, we flush them here.
        $uow->computeChangeSets();
        if ($uow->hasPendingInsertions() || $uow->getScheduledEntityUpdates() !== []) {
            $em->flush();
        }

        //The comment provided by the user is kept, as it applies to everything that is saved by the request
        $this->eventUndoHelper->clearUndoneEvent();
    }

    /**
     * Check if the given element class has restrictions to its fields.
     *
     * @return bool True if there are restrictions, and further checking is needed
     */
    public function hasFieldRestrictions(AbstractDBElement $element): bool
    {
        foreach (array_keys(static::FIELD_BLACKLIST) as $class) {
            /** @var string $class */
            if ($element instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if the field of the given element should be saved (if it is not blacklisted).
     */
    public function shouldFieldBeSaved(AbstractDBElement $element, string $field_name): bool
    {
        foreach (static::FIELD_BLACKLIST as $class => $blacklist) {
            /** @var string $class */
            if ($element instanceof $class && in_array($field_name, $blacklist, true)) {
                return false;
            }
        }

        //By default, allow every field.
        return true;
    }

    /**
     * Adds the comment of the user, and the event that is currently undone, to the log entry.
     */
    private function addUserInput(ElementCreatedLogEntry|ElementEditedLogEntry|ElementDeletedLogEntry $log): void
    {
        if ($this->eventCommentHelper->isMessageSet()) {
            $log->setComment($this->eventCommentHelper->getMessage());
        }
        $this->eventUndoHelper->applyTo($log);
    }

    /**
     * @param  string[]  $old_names
     * @param  string[]  $new_names
     */
    private function logAlternativeNamesChanged(AbstractStructuralDBElement $element, array $old_names, array $new_names): void
    {
        $log = new ElementEditedLogEntry($element);
        if ($this->settings->saveOldData) {
            $log->setOldData(['alternative_names' => $old_names]);
            if ($this->settings->saveNewData) {
                $log->setNewData(['alternative_names' => $new_names]);
            }
        } elseif ($this->settings->saveChangedFields) {
            $log->setChangedFields(['alternative_names']);
        }
        $this->addUserInput($log);
        $this->logger->logFromOnFlush($log);
    }

    protected function logElementDeleted(AbstractDBElement $entity, EntityManagerInterface $em): void
    {
        $log = new ElementDeletedLogEntry($entity);
        $this->addUserInput($log);
        if ($this->settings->saveRemovedData) {
            //The 4th param is important here, as we delete the element...
            $this->saveChangeSet($entity, $log, $em, true);

            // Merge alternative names into old data (not captured by getOriginalEntityData)
            if ($entity instanceof AbstractStructuralDBElement) {
                $altNames = $entity->getAlternativeNames();
                if ($altNames !== []) {
                    $oldData = $log->getOldData();
                    $oldData['alternative_names'] = $altNames;
                    $log->setOldData($oldData);
                }
            }
        }
        $this->logger->logFromOnFlush($log);

        if ($this->settings->saveOldData) {
            $this->logRemovalFromCollections($entity, $em);
        }
    }

    /**
     * Logs the deletion of the element for all elements, that had it in one of their collections.
     */
    private function logRemovalFromCollections(AbstractDBElement $entity, EntityManagerInterface $em): void
    {
        $mappings = $em->getClassMetadata($entity::class)->getAssociationMappings();
        foreach (static::TRIGGER_ASSOCIATION_LOG_WHITELIST as $class => $fields) {
            if (!$entity instanceof $class) {
                continue;
            }
            foreach (array_intersect_key($mappings, array_flip($fields)) as $field => $mapping) {
                $changed = $this->propertyAccessor->getValue($entity, $field);
                //The element could have already been detached from its owner
                if (!$changed instanceof AbstractDBElement) {
                    continue;
                }
                $log = new CollectionElementDeleted($changed, $mapping['inversedBy'], $entity);
                $this->eventUndoHelper->applyTo($log);
                $this->logger->logFromOnFlush($log);
            }
        }
    }

    protected function logElementEdited(AbstractDBElement $entity, EntityManagerInterface $em): void
    {
        $uow = $em->getUnitOfWork();

        /* We have to call that here again, so the foreign entity timestamps, that were changed in updateTimestamp
           get persisted */
        $changeSet = $uow->getEntityChangeSet($entity);
        $tagChange = $this->getTagChange($entity);

        //Skip log entry, if only the lastModified field has changed...
        if (count($changeSet) === 1 && isset($changeSet['lastModified']) && $tagChange === null) {
            return;
        }

        $log = new ElementEditedLogEntry($entity);
        if ($this->settings->saveOldData) {
            $this->saveChangeSet($entity, $log, $em);
        } elseif ($this->settings->saveChangedFields) {
            $changed_fields = array_keys($uow->getEntityChangeSet($entity));
            if ($tagChange !== null) {
                $changed_fields[] = 'tags';
            }
            //Remove lastModified field, as this is always changed (gives us no additional info)
            $changed_fields = array_diff($changed_fields, ['lastModified']);
            $log->setChangedFields($changed_fields);
        }
        $this->addUserInput($log);
        $this->logger->logFromOnFlush($log);
    }

    /**
     * Filter out every forbidden field and return the cleaned array.
     */
    protected function filterFieldRestrictions(AbstractDBElement $element, array $fields): array
    {
        unset($fields['lastModified']);

        if (!$this->hasFieldRestrictions($element)) {
            return $fields;
        }

        return array_filter($fields, function ($value, $key) use ($element) {
            //Associative array (save changed data) case
            if (is_string($key)) {
                return $this->shouldFieldBeSaved($element, $key);
            }

            return $this->shouldFieldBeSaved($element, $value);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Restrict the length of every string in the given array to MAX_STRING_LENGTH, to save memory in the case of very
     * long strings (e.g. images in notes)
     */
    protected function fieldLengthRestrict(array $fields): array
    {
        return array_map(
            static function ($value) {
                if (is_string($value)) {
                    return mb_strimwidth($value, 0, self::MAX_STRING_LENGTH, '...');
                }

                return $value;
            }, $fields);
    }

    protected function saveChangeSet(AbstractDBElement $entity, AbstractLogEntry $logEntry, EntityManagerInterface $em, bool $element_deleted = false): void
    {
        $new_data = null;
        $uow = $em->getUnitOfWork();

        if (!$logEntry instanceof ElementEditedLogEntry && !$logEntry instanceof ElementDeletedLogEntry) {
            throw new \InvalidArgumentException('$logEntry must be ElementEditedLogEntry or ElementDeletedLogEntry!');
        }

        if ($element_deleted) { //If the element was deleted we can use getOriginalData to save its content
            $old_data = $uow->getOriginalEntityData($entity);
            //If the element was changed too, the original data already contains the new values, which were never saved
            foreach ($uow->getEntityChangeSet($entity) as $field => $change) {
                if (is_array($change)) {
                    $old_data[$field] = $change[0];
                }
            }
            //The tags are not part of the original data, as they are stored in a table of their own
            if ($entity instanceof Part) {
                $old_data['tags'] = $entity->getTags();
            }
        } else { //Otherwise we have to get it from entity changeset
            $changeSet = $uow->getEntityChangeSet($entity);
            //Tags used to be a field of the part, so they are still logged like one, in the same comma separated form
            $tagChange = $this->getTagChange($entity);
            if ($tagChange !== null) {
                $changeSet['tags'] = $tagChange;
            }
            $old_data = array_combine(array_keys($changeSet), array_column($changeSet, 0));
            //If save_new_data is enabled, we extract it from the change set
            if ($this->settings->saveNewData && $this->settings->saveOldData) { //Only useful if we save old data too
                $new_data = array_combine(array_keys($changeSet), array_column($changeSet, 1));
            }
        }
        $old_data = $this->filterFieldRestrictions($entity, $old_data);

        //Do not restrict the length of the old data, otherwise long texts would be cut off when undoing the change
        $logEntry->setOldData($old_data);
        //Older versions cut off long texts here, which can not be told from the entry otherwise
        $logEntry->markOldDataComplete();

        if ($new_data !== [] && $new_data !== null) {
            $new_data = $this->filterFieldRestrictions($entity, $new_data);
            $new_data = $this->fieldLengthRestrict($new_data);

            $logEntry->setNewData($new_data);
        }
    }

    /**
     * Returns the change of the tags of the given part in this flush, as the comma separated tag names before and
     * after the change, or null if the tags were not changed.
     * @return array{0: string, 1: string}|null
     */
    protected function getTagChange(AbstractDBElement $entity): ?array
    {
        if (!$entity instanceof Part) {
            return null;
        }

        $tags = $entity->getTagEntities();
        if (!$tags instanceof PersistentCollection || !TagAssignmentListener::hasChanged($tags)) {
            return null;
        }

        $before = array_map(static fn(Tag $tag): string => $tag->getName(), $tags->getSnapshot());
        usort($before, strnatcasecmp(...));

        return [implode(Tag::SEPARATOR, $before), $entity->getTags()];
    }

    /**
     * Check if the given entity can be logged.
     *
     * @return bool true, if the given entity can be logged
     */
    protected function validEntity(object $entity): bool
    {
        //Dont log OAuthTokens
        if ($entity instanceof OAuthToken) {
            return false;
        }

        //Dont log logentries itself!
        return $entity instanceof AbstractDBElement && !$entity instanceof AbstractLogEntry;
    }
}
