<?php

declare(strict_types=1);

/*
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

namespace App\EntityListeners;

use App\Entity\ProjectSystem\PlannedProject;
use App\Entity\ProjectSystem\PlannedProjectStatus;
use App\Entity\ProjectSystem\Project;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * If a project is deleted, this listener clears the project reference of its finished (built or cancelled) planned
 * projects, which are kept as history. The "ON DELETE SET NULL" of the foreign key can not be relied on, as it is
 * not enforced on SQLite (unless foreign key enforcement is enabled), which would leave the history entries
 * pointing to a project that does not exist anymore.
 *
 * Planned projects that are still active must never lose their project (their reservations belong to its BOM
 * entries). The normal deletion paths already refuse to delete such a project with a friendly message, so
 * this only catches paths we didn't anticipate.
 */
#[AsDoctrineListener(event: Events::onFlush)]
class ProjectPlannedProjectUnlinkListener
{
    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if (!$entity instanceof Project || null === $entity->getID()) {
                continue;
            }

            /** @var PlannedProject[] $plans */
            $plans = $em->getRepository(PlannedProject::class)->findBy(['project' => $entity]);

            foreach ($plans as $plan) {
                if ($uow->isScheduledForDelete($plan)) {
                    continue;
                }

                if (PlannedProjectStatus::PLANNED === $plan->getStatus()) {
                    throw new \RuntimeException('Cannot remove a project that still has active planned projects!');
                }

                $plan->setProject(null);

                $uow->recomputeSingleEntityChangeSet(
                    $em->getClassMetadata(PlannedProject::class),
                    $plan
                );
            }
        }
    }
}
