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

use App\Entity\ProjectSystem\PlannedProject;
use App\Entity\ProjectSystem\PlannedProjectStatus;
use App\Entity\ProjectSystem\Project;
use App\Services\AdminPages\AbstractAdminPageExtension;
use App\Services\Trees\StructuralElementRecursionHelper;
use Doctrine\ORM\EntityManagerInterface;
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
     * A project that still has an active (not yet built/cancelled) planned project referencing it must not be
     * deleted, as that plan's reservations would otherwise be orphaned, breaking the reservation invariant.
     * For a recursive deletion this applies to every sub-project that is deleted, too.
     */
    public function checkDelete(object $entity): bool
    {
        if (!$entity instanceof Project) {
            throw new \InvalidArgumentException('Expected Project, got ' . $entity::class . '.');
        }

        $projects = [$entity];
        if ($this->requestStack->getCurrentRequest()?->get('delete_recursive', false)) {
            //This includes the project itself
            $projects = [];
            $this->recursionHelper->execute($entity, static function (Project $element) use (&$projects): void {
                $projects[] = $element;
            });
        }

        $active_plans = $this->entityManager->getRepository(PlannedProject::class)->count([
            'project' => $projects,
            'status' => PlannedProjectStatus::PLANNED,
        ]);

        if ($active_plans > 0) {
            /** @var Session $session */
            $session = $this->requestStack->getSession();
            $session->getFlashBag()->add('error', 'project.delete.blocked_by_planned_projects');

            return false;
        }

        return true;
    }
}
