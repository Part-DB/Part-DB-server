<?php

declare(strict_types=1);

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
namespace App\Twig;

use App\Services\Trees\CustomViewTreeBuilder;
use App\Services\Trees\ToolsTreeBuilder;
use App\Settings\BehaviorSettings\SidebarItems;
use App\Settings\BehaviorSettings\SidebarSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

final readonly class SidebarExtension
{
    public function __construct(private SidebarSettings $sidebarSettings, private Security $security,
        private ToolsTreeBuilder $toolsTreeBuilder, private CustomViewTreeBuilder $customViewTreeBuilder)
    {
    }

    /**
     * Returns the configured sidebar items, which the current user is allowed to see.
     * If this is empty, the sidebar is not rendered at all.
     * @return SidebarItems[]
     */
    #[AsTwigFunction(name: 'sidebar_items')]
    public function sidebarItems(): array
    {
        return array_values(array_filter($this->sidebarSettings->items, $this->isItemVisible(...)));
    }

    /**
     * Checks if the current user is allowed to see the given sidebar item (as panel or as data source in the dropdown).
     */
    #[AsTwigFunction(name: 'sidebar_item_visible')]
    public function isItemVisible(SidebarItems|string $item): bool
    {
        if (is_string($item)) {
            $item = SidebarItems::from($item);
        }

        return match ($item) {
            SidebarItems::CATEGORIES => $this->canReadParts('@categories.read'),
            SidebarItems::LOCATIONS => $this->canReadParts('@storelocations.read'),
            SidebarItems::FOOTPRINTS => $this->canReadParts('@footprints.read'),
            SidebarItems::MANUFACTURERS => $this->canReadParts('@manufacturers.read'),
            SidebarItems::SUPPLIERS => $this->canReadParts('@suppliers.read'),
            SidebarItems::TAGS => $this->canReadParts('@tags.read'),
            SidebarItems::PROJECTS => $this->security->isGranted('@projects.read'),
            //The tools tree only contains the entries the user is allowed to use
            SidebarItems::TOOLS => $this->toolsTreeBuilder->getTree() !== [],
            SidebarItems::CUSTOM_VIEWS => $this->customViewTreeBuilder->isAvailable(),
        };
    }

    private function canReadParts(string $permission): bool
    {
        return $this->security->isGranted($permission) && $this->security->isGranted('@parts.read');
    }
}
