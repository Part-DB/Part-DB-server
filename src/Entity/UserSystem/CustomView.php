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

namespace App\Entity\UserSystem;

use App\DataTables\Filters\PartFilter;
use App\EntityListeners\TreeCacheInvalidationListener;
use App\Entity\Attribute\EntityConfig;
use App\Entity\Base\AbstractNamedDBElement;
use App\Repository\UserSystem\CustomViewRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use Omines\DataTablesBundle\DataTable;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A custom view of the parts: a filter of the part list and its sort order, which a user saved under a name, so that
 * the list can be opened again later. The filter is stored in its normalized form (see PartFilter::toNormalized()),
 * so it does not depend on the filter form or the page it was saved from.
 * A shared view is visible to all users, not only to its owner.
 */
#[ORM\Entity(repositoryClass: CustomViewRepository::class)]
#[ORM\EntityListeners([TreeCacheInvalidationListener::class])]
#[ORM\Table(name: 'custom_views')]
#[ORM\Index(columns: ['id_owner'], name: 'custom_views_idx_owner')]
//The page of a view is the list of its parts (see EntityURLGenerator::infoURL()), the other routes use the route base
#[EntityConfig(routeBase: 'custom_view', icon: 'fa-eye')]
class CustomView extends AbstractNamedDBElement
{
    public const SORT_DIRECTIONS = [DataTable::SORT_ASCENDING, DataTable::SORT_DESCENDING];

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_owner', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    protected ?User $owner = null;

    /**
     * @var bool If true, the view is visible to all users and not only to its owner
     */
    #[ORM\Column(type: Types::BOOLEAN)]
    protected bool $shared = false;

    /**
     * @var array<string, mixed> The normalized PartFilter of the view (see PartFilter::toNormalized())
     */
    #[ORM\Column(name: 'filter_data', type: Types::JSON)]
    protected array $filter = ['version' => PartFilter::NORMALIZED_VERSION, 'constraints' => []];

    /**
     * @var string|null The name of the column of the parts table, by which the view is sorted. Null for the default order.
     */
    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    protected ?string $sortColumn = null;

    #[ORM\Column(type: Types::STRING, length: 4, nullable: true)]
    #[Assert\Choice(choices: self::SORT_DIRECTIONS)]
    protected ?string $sortDirection = null;

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): self
    {
        $this->owner = $owner;
        return $this;
    }

    public function isShared(): bool
    {
        return $this->shared;
    }

    public function setShared(bool $shared): self
    {
        $this->shared = $shared;
        return $this;
    }

    /**
     * Returns the normalized filter of this view (see PartFilter::toNormalized()).
     * @return array<string, mixed>
     */
    public function getFilter(): array
    {
        return $this->filter;
    }

    /**
     * Stores the enabled constraints of the given filter as the filter of this view.
     */
    public function setFilter(PartFilter $filter): self
    {
        $this->filter = $filter->toNormalized();
        return $this;
    }

    /**
     * Applies the filter of this view to the given filter.
     * @return string[] The names of the constraints, which could not be restored (e.g. as an entity was deleted)
     * @throws \InvalidArgumentException If the stored filter is invalid as a whole
     */
    public function applyFilterTo(PartFilter $filter, EntityManagerInterface $entityManager): array
    {
        return $filter->fromNormalized($this->filter, $entityManager);
    }

    public function getSortColumn(): ?string
    {
        return $this->sortColumn;
    }

    public function getSortDirection(): ?string
    {
        return $this->sortDirection;
    }

    /**
     * Sets the column of the parts table, by which the view is sorted, and the direction. Null resets the view to
     * the default order.
     */
    public function setSort(?string $column, string $direction = DataTable::SORT_ASCENDING): self
    {
        if ($column !== null && !in_array($direction, self::SORT_DIRECTIONS, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid sort direction "%s"!', $direction));
        }

        $this->sortColumn = $column;
        $this->sortDirection = $column !== null ? $direction : null;

        return $this;
    }

    /**
     * Returns the order of the view in the form of the "order" option of the PartsDataTable, or null for the default order.
     * @return array{0: string, 1: string}|null
     */
    public function getTableOrder(): ?array
    {
        if ($this->sortColumn === null) {
            return null;
        }

        return [$this->sortColumn, $this->sortDirection ?? DataTable::SORT_ASCENDING];
    }
}
