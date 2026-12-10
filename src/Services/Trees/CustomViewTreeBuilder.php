<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Services\Trees;

use App\Entity\UserSystem\CustomView;
use App\Entity\UserSystem\User;
use App\Helpers\Trees\TreeViewNode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the tree of the custom views for the sidebar: the own views of the current user and the shared views of all
 * users under separate nodes. The views are a flat list, so the nodes are assembled by hand like in the
 * PlannedBuildTreeBuilder.
 */
class CustomViewTreeBuilder implements ResetInterface
{
    /**
     * @var array<int|string, bool> Whether there are views, which the user can see, by the ID of the user. The result is
     * needed several times per request (for every place, where the sidebar items are checked), so the query is only done once.
     */
    private array $hasVisibleViews = [];

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Returns true, if the tree of the custom views has any content for the current user: either they can save own
     * views, or there are views they can open (shared views, or own views saved before the permission was removed).
     */
    public function isAvailable(): bool
    {
        if (!$this->security->isGranted('@parts.read')) {
            return false;
        }

        $user = $this->security->getUser();

        return $this->security->isGranted('create', CustomView::class)
            || $this->hasVisibleViews($user instanceof User ? $user : null);
    }

    /**
     * Clears the result of the queries, so that it is not kept between requests, if the service lives longer than one.
     */
    public function reset(): void
    {
        $this->hasVisibleViews = [];
    }

    private function hasVisibleViews(?User $user): bool
    {
        return $this->hasVisibleViews[$user?->getID() ?? 'anonymous']
            ??= $this->entityManager->getRepository(CustomView::class)->hasVisibleFor($user);
    }

    /**
     * @return TreeViewNode[]
     */
    public function getTree(): array
    {
        if (!$this->security->isGranted('@parts.read')) {
            return [];
        }

        $user = $this->security->getUser();
        $views = $this->entityManager->getRepository(CustomView::class)->findVisibleFor($user instanceof User ? $user : null);

        $own = [];
        $shared = [];
        foreach ($views as $view) {
            $node = (new TreeViewNode($view->getName(),
                $this->urlGenerator->generate('part_list_custom_view', ['id' => $view->getID()])))
                ->setId($view->getID());

            if ($view->isShared()) {
                $shared[] = $node;
            } else {
                $own[] = $node;
            }
        }

        $listUrl = $this->urlGenerator->generate('custom_view_list');
        $tree = [];

        //Show the node of the own views also without views, so that the user finds out how to create one
        if ($own !== [] || $this->security->isGranted('create', CustomView::class)) {
            $tree[] = (new TreeViewNode($this->translator->trans('custom_view.tree.own'), $listUrl, $own !== [] ? $own : null))
                ->setIcon('fa-fw fa-treeview fa-solid fa-user')
                ->setExpanded();
        }

        if ($shared !== []) {
            $tree[] = (new TreeViewNode($this->translator->trans('custom_view.tree.shared'), $listUrl, $shared))
                ->setIcon('fa-fw fa-treeview fa-solid fa-users')
                ->setExpanded();
        }

        return $tree;
    }
}
