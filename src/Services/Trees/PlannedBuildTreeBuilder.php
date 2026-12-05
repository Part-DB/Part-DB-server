<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Services\Trees;

use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Helpers\Trees\TreeViewNode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the "Planned Builds" node that is appended to the Projects sidebar tree. Unlike Project itself,
 * PlannedBuild is a flat (non-hierarchical) list, so this hand-assembles a single group node with leaf
 * children, mirroring ToolsTreeBuilder's style rather than the generic TreeViewGenerator (which is built
 * around hierarchical AbstractStructuralDBElement classes).
 */
class PlannedBuildTreeBuilder
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Returns the "Planned Builds" tree node (as a single-element array), or an empty array if the current
     * user is not allowed to see planned builds at all.
     *
     * @return TreeViewNode[]
     */
    public function getTree(): array
    {
        //Planned build pages show the parts and projects they use, so they also need the permission to read those
        if (!$this->security->isGranted('@planned_builds.read') || !$this->security->isGranted('@projects.read')
            || !$this->security->isGranted('@parts.read')) {
            return [];
        }

        $plannedBuilds = $this->entityManager->getRepository(PlannedBuild::class)->findBy(
            ['status' => PlannedBuildStatus::PLANNED],
            ['name' => 'ASC']
        );

        $children = array_map(function (PlannedBuild $plannedBuild): TreeViewNode {
            $node = new TreeViewNode(
                $plannedBuild->getName(),
                $this->urlGenerator->generate('planned_build_info', ['id' => $plannedBuild->getID()])
            );
            $node->setId($plannedBuild->getID());

            return $node;
        }, $plannedBuilds);

        return [
            (new TreeViewNode(
                $this->translator->trans('planned_build.labelp'),
                $this->urlGenerator->generate('planned_build_index'),
                $children
            ))->setIcon('fa-fw fa-treeview fa-solid fa-list-check'),
        ];
    }
}
