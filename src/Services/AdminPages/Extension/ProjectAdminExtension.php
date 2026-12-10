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

namespace App\Services\AdminPages\Extension;

use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Services\AdminPages\AbstractAdminPageExtension;
use App\Services\Trees\StructuralElementRecursionHelper;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;

final class ProjectAdminExtension extends AbstractAdminPageExtension
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly StructuralElementRecursionHelper $recursionHelper,
    ) {
    }

    /**
     * BOM entries that stock is reserved for (by planned builds) must not be removed in the BOM of the edit form, like
     * they can not be deleted otherwise. Without this check, saving would fail with an error when the removed entries
     * are deleted.
     */
    public function onEditFormValid(FormInterface $form, object $entity): bool
    {
        if (!$entity instanceof Project) {
            throw new \InvalidArgumentException('Expected Project, got ' . $entity::class . '.');
        }

        $bom_entries = $entity->getBomEntries();
        if (!$bom_entries instanceof PersistentCollection) {
            return true;
        }

        $blocked = array_filter($bom_entries->getDeleteDiff(),
            static fn (ProjectBOMEntry $entry): bool => !$entry->getReservations()->isEmpty());
        if ($blocked === []) {
            return true;
        }

        //Nothing is saved. Show the blocked entries in the form again, so the user can see which ones are affected.
        foreach ($blocked as $entry) {
            $entity->addBomEntry($entry);
        }

        /** @var Session $session */
        $session = $this->requestStack->getSession();
        $session->getFlashBag()->add('error', 'project.bom_entry.delete.blocked_by_reservations');

        return false;
    }

    /**
     * A project that still has an active (not yet built/cancelled) planned build referencing it must not be
     * deleted, as that plan's reservations would otherwise be orphaned, breaking the reservation invariant.
     * For a recursive deletion this applies to every sub-project that is deleted, too.
     */
    public function checkDelete(object $entity): bool
    {
        if (!$entity instanceof Project) {
            throw new \InvalidArgumentException('Expected Project, got ' . $entity::class . '.');
        }

        $projects = [$entity];
        if ($this->requestStack->getCurrentRequest()?->request->getBoolean('delete_recursive')) {
            //This includes the project itself
            $projects = [];
            $this->recursionHelper->execute($entity, static function (Project $element) use (&$projects): void {
                $projects[] = $element;
            });
        }

        $active_plans = $this->entityManager->getRepository(PlannedBuild::class)->count([
            'project' => $projects,
            'status' => PlannedBuildStatus::PLANNED,
        ]);

        if ($active_plans > 0) {
            /** @var Session $session */
            $session = $this->requestStack->getSession();
            $session->getFlashBag()->add('error', 'project.delete.blocked_by_planned_builds');

            return false;
        }

        //Deleting a project also deletes its builds part, whose stock could be reserved by planned builds of other
        //projects (which use the builds part in their BOM)
        foreach ($projects as $project) {
            if ($project->getBuildPart() instanceof Part && $project->getBuildPart()->hasReservations()) {
                /** @var Session $session */
                $session = $this->requestStack->getSession();
                $session->getFlashBag()->add('error', 'project.delete.blocked_by_build_part_reservations');

                return false;
            }
        }

        return true;
    }
}
