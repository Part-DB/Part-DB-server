<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2025 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\EntityListeners;

use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Event\OnFlushEventArgs;

/**
 * If a part is deleted, this listener makes sure that all ProjectBOMEntries that reference this part, are updated
 * to not reference the part anymore, but instead store the part name in the name field.
 *
 * This has to be done on the onFlush event, and must skip BOM entries that are themselves already scheduled for
 * deletion (e.g. because their Project is being removed in the same flush, which cascade-removes them too) -
 * not, as one might expect, unconditionally null the reference from a preRemove entity listener. Doctrine's
 * UnitOfWork::computeDeleteExecutionOrder() decides the DELETE statement order by reading each entity's
 * *current* in-memory association value: if a BOM entry is scheduled for deletion together with its part and
 * a preRemove listener already nulled bom_entry->part beforehand, Doctrine no longer sees any dependency
 * between the two and may delete the "parts" row before the "project_bom_entries" row - which still has its
 * old id_part value in the database, since an entity scheduled for deletion never gets an UPDATE - causing a
 * foreign key violation. Entries that are *not* also being deleted still need to be unlinked here, and since
 * onFlush fires after the main changeset computation, recomputeSingleEntityChangeSet() is required for that
 * mutation to actually be persisted.
 */
#[AsDoctrineListener(event: Events::onFlush)]
class PartProjectBOMEntryUnlinkListener
{
    /** @var int The length of the name column of the BOM entries */
    private const MAX_NAME_LENGTH = 255;

    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();
        $uow = $em->getUnitOfWork();

        /** @var array<int, array<string, true>> $used_names The names used in the BOM of each project, by its object id */
        $used_names = [];

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if (!$entity instanceof Part) {
                continue;
            }

            // Iterate over all ProjectBOMEntries that use this part and put the part name into the name field
            foreach ($entity->getProjectBomEntries() as $bom_entry) {
                if ($uow->isScheduledForDelete($bom_entry)) {
                    continue;
                }

                $old_name = $bom_entry->getName();
                $new_name = $old_name === null || trim($old_name) === ''
                    ? $entity->getName()
                    : $old_name . ' (' . $entity->getName() . ')';

                $project = $bom_entry->getProject();
                if ($project !== null) {
                    $project_key = spl_object_id($project);
                    $used_names[$project_key] ??= $this->getUsedNames($em, $project);
                    $new_name = $this->makeNameUnique($new_name, $used_names[$project_key]);
                    $used_names[$project_key][mb_strtolower($new_name)] = true;
                }
                $bom_entry->setName($new_name);

                $old_comment = $bom_entry->getComment();
                if ($old_comment === null || trim($old_comment) === '') {
                    $bom_entry->setComment('Part was deleted: ' . $entity->getName());
                } else {
                    $bom_entry->setComment($old_comment . "\n\n Part was deleted: " . $entity->getName());
                }

                //Remove the part reference
                $bom_entry->setPart(null);

                $uow->recomputeSingleEntityChangeSet(
                    $em->getClassMetadata(ProjectBOMEntry::class),
                    $bom_entry
                );
            }
        }
    }

    /**
     * Returns the names of the BOM entries of the given project as keys (in lower case).
     * The names are queried directly, to not load the whole BOM just because one of its parts is deleted.
     * @return array<string, true>
     */
    private function getUsedNames(EntityManagerInterface $em, Project $project): array
    {
        $uow = $em->getUnitOfWork();
        $names = [];

        if ($project->getID() !== null) {
            $rows = $em->createQueryBuilder()
                ->select('bom_entry.id', 'bom_entry.name')
                ->from(ProjectBOMEntry::class, 'bom_entry')
                ->where('bom_entry.project = :project')
                ->setParameter('project', $project)
                ->getQuery()
                ->getArrayResult();

            foreach ($rows as $row) {
                //Loaded entries can have changes, which are not written to the database yet
                $loaded = $uow->tryGetById($row['id'], ProjectBOMEntry::class);
                if ($loaded instanceof ProjectBOMEntry && $uow->isScheduledForDelete($loaded)) {
                    continue;
                }
                $names[] = $loaded instanceof ProjectBOMEntry ? $loaded->getName() : $row['name'];
            }
        }

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof ProjectBOMEntry && $entity->getProject() === $project) {
                $names[] = $entity->getName();
            }
        }

        $result = [];
        foreach ($names as $name) {
            if ($name !== null) {
                $result[mb_strtolower($name)] = true;
            }
        }

        return $result;
    }

    /**
     * Shortens the name to the length of the database column, and appends a number if it is already used: The names in
     * a BOM have to be unique, otherwise the project could not be saved anymore.
     * @param  array<string, true>  $used_names
     */
    private function makeNameUnique(string $name, array $used_names): string
    {
        $result = mb_substr($name, 0, self::MAX_NAME_LENGTH);
        for ($i = 2; isset($used_names[mb_strtolower($result)]); $i++) {
            $suffix = ' (' . $i . ')';
            $result = mb_substr($name, 0, self::MAX_NAME_LENGTH - mb_strlen($suffix)) . $suffix;
        }

        return $result;
    }
}
