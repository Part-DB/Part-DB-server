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
namespace App\Entity\ProjectSystem;

use ApiPlatform\Doctrine\Common\Filter\DateFilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Serializer\Filter\PropertyFilter;
use App\ApiPlatform\Filter\EntityFilter;
use App\ApiPlatform\Filter\LikeFilter;
use App\ApiPlatform\Filter\MultiSortFilter;
use App\Entity\Base\AbstractNamedDBElement;
use App\Entity\Parts\PartLot;
use App\EntityListeners\TreeCacheInvalidationListener;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use App\Validator\Constraints\Year2038BugWorkaround;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A PlannedBuild represents a reservation of stock (of a Project's BOM parts) for a future build of that
 * project, without immediately consuming the stock. See PartLotReservation for the actual per-lot reservations.
 *
 * @see \App\Tests\Entity\ProjectSystem\PlannedBuildTest
 */
#[ORM\Entity]
#[ORM\EntityListeners([TreeCacheInvalidationListener::class])]
#[ORM\Table(name: 'planned_builds')]
#[ApiResource(
    operations: [
        //Like the planned build pages: a plan is only useful together with the project and parts it is about
        new Get(security: 'is_granted("read", object) and is_granted("@projects.read") and is_granted("@parts.read")'),
        new GetCollection(security: 'is_granted("@planned_builds.read") and is_granted("@projects.read") and is_granted("@parts.read")'),
    ],
    normalizationContext: ['groups' => ['planned_build:read', 'api:basic:read'], 'openapi_definition_name' => 'Read'],
)]
#[QueryParameter(key: 'properties', filter: new PropertyFilter())]
#[QueryParameter(key: ':property', filter: EntityFilter::class, properties: ['project'])]
#[QueryParameter(key: ':property', filter: new LikeFilter(), properties: ['name', 'comment'])]
#[QueryParameter(key: 'status', filter: new ExactFilter(), castToArray: false, schema: ['type' => 'string', 'enum' => ['planned', 'built', 'cancelled']])]
#[QueryParameter(key: ':property', filter: new DateFilter(), properties: ['completedAt', 'addedDate', 'lastModified'], filterContext: DateFilterInterface::EXCLUDE_NULL)]
#[QueryParameter(key: 'order', filter: new MultiSortFilter(), properties: ['name', 'id', 'addedDate', 'lastModified', 'completedAt'])]
class PlannedBuild extends AbstractNamedDBElement
{
    /**
     * @var Project|null The project (BOM template) this plan was created from. Kept nullable so a built/cancelled
     *                    plan survives as history if the template project is later deleted.
     *                    Only its IRI is given by the API: its details need the permission to read projects.
     */
    #[Groups(['planned_build:read'])]
    #[ApiProperty(readableLink: false)]
    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(name: 'id_project', nullable: true, onDelete: 'SET NULL')]
    protected ?Project $project = null;

    #[Groups(['planned_build:read'])]
    #[ORM\Column(type: Types::TEXT)]
    protected string $comment = '';

    #[Assert\Positive]
    #[Groups(['planned_build:read'])]
    #[ORM\Column(name: 'number_of_builds', type: Types::INTEGER)]
    protected int $numberOfBuilds = 1;

    #[Groups(['planned_build:read'])]
    #[ORM\Column(type: Types::STRING, length: 20, enumType: PlannedBuildStatus::class)]
    protected PlannedBuildStatus $status = PlannedBuildStatus::PLANNED;

    /**
     * @var Collection<int, PartLotReservation> The stock currently held back for this plan. Only a plan that is
     *                                          still PLANNED has reservations: building or cancelling it releases them.
     */
    #[ORM\OneToMany(targetEntity: PartLotReservation::class, mappedBy: 'plannedBuild', cascade: ['persist', 'remove'], orphanRemoval: true)]
    protected Collection $reservations;

    /**
     * @var array<int, array{part_id: int|null, part_name: string, bom_entry_name: string|null, mountnames: string, unit?: array{symbol: string, is_integer: bool, use_si_prefix: bool}, needed: float, lots: array<int, array{name: string, storage_location: string|null, amount: float}>}>|null
     *      Snapshot of which parts (and from which lots) were actually consumed when this plan was built, so the
     *      plan keeps a record of that even after the parts, lots or the source project are changed or deleted.
     *      Null as long as the plan has not been built.
     */
    #[ORM\Column(name: 'built_parts', type: Types::JSON, nullable: true)]
    protected ?array $builtParts = null;

    /**
     * @var \DateTimeImmutable|null When this plan was built or cancelled. Null as long as it is planned. This is kept
     *      separately from the last modification date, as the plan can still be changed afterward (e.g. its project
     *      link is cleared when the project is deleted).
     */
    #[Groups(['planned_build:read'])]
    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Year2038BugWorkaround]
    protected ?\DateTimeImmutable $completedAt = null;

    public function __construct()
    {
        $this->reservations = new ArrayCollection();
    }

    public function getProject(): ?Project
    {
        return $this->project;
    }

    public function setProject(?Project $project): self
    {
        $this->project = $project;
        return $this;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function setComment(string $comment): self
    {
        $this->comment = $comment;
        return $this;
    }

    public function getNumberOfBuilds(): int
    {
        return $this->numberOfBuilds;
    }

    public function setNumberOfBuilds(int $numberOfBuilds): self
    {
        $this->numberOfBuilds = $numberOfBuilds;
        return $this;
    }

    public function getStatus(): PlannedBuildStatus
    {
        return $this->status;
    }

    public function setStatus(PlannedBuildStatus $status): self
    {
        $this->status = $status;

        //Remember when the plan was built or cancelled
        if (PlannedBuildStatus::PLANNED === $status) {
            $this->completedAt = null;
        } elseif (!$this->completedAt instanceof \DateTimeImmutable) {
            $this->completedAt = new \DateTimeImmutable();
        }

        return $this;
    }

    /**
     * Returns when this plan was built or cancelled, or null if it is still planned.
     */
    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }

    /**
     * @return Collection<int, PartLotReservation>
     */
    public function getReservations(): Collection
    {
        return $this->reservations;
    }

    public function addReservation(PartLotReservation $reservation): self
    {
        $this->reservations->add($reservation);
        return $this;
    }

    public function removeReservation(PartLotReservation $reservation): self
    {
        $this->reservations->removeElement($reservation);
        return $this;
    }

    /**
     * @return array<int, array{part_id: int|null, part_name: string, bom_entry_name: string|null, mountnames: string, unit?: array{symbol: string, is_integer: bool, use_si_prefix: bool}, needed: float, lots: array<int, array{name: string, storage_location: string|null, amount: float}>}>|null
     */
    public function getBuiltParts(): ?array
    {
        return $this->builtParts;
    }

    /**
     * @param array<int, array{part_id: int|null, part_name: string, bom_entry_name: string|null, mountnames: string, unit?: array{symbol: string, is_integer: bool, use_si_prefix: bool}, needed: float, lots: array<int, array{name: string, storage_location: string|null, amount: float}>}>|null $builtParts
     */
    public function setBuiltParts(?array $builtParts): self
    {
        $this->builtParts = $builtParts;
        return $this;
    }

    /**
     * Returns the total amount that has to be reserved/built for the given BOM entry, based on the number of
     * planned builds. Mirrors ProjectBuildRequest::getNeededAmountForBOMEntry().
     */
    public function getRequiredAmountForBOMEntry(ProjectBOMEntry $entry): float
    {
        $amount = $entry->getQuantity() * $this->numberOfBuilds;

        if ($entry->getPart() && !$entry->getPart()->useFloatAmount()) {
            return round($amount);
        }

        //Rounded at the stock precision, so floating point noise (e.g. 0.1 * 3 = 0.30000000000000004) is not missing
        return round($amount, PartLot::AMOUNT_PRECISION);
    }

    /**
     * Returns the amount that is currently reserved by this plan for the given BOM entry (sum over all lots).
     * Only reservations on lots of the part the BOM entry currently uses are counted: if the BOM entry was
     * changed to another part after planning, the reservations of the old part do not cover the new one.
     */
    public function getReservedAmountForBOMEntry(ProjectBOMEntry $entry): float
    {
        $sum = 0.0;
        foreach ($this->reservations as $reservation) {
            if ($reservation->getBomEntry() === $entry && $reservation->getPartLot()->getPart() === $entry->getPart()) {
                $sum += $reservation->getAmount();
            }
        }

        //Like the stock amounts, so that e.g. 0.7 + 0.2 (= 0.8999999999999999) covers a need of 0.9
        return round($sum, PartLot::AMOUNT_PRECISION);
    }
}
