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

namespace App\Entity\ProjectSystem;

use App\Validator\Constraints\FiniteNumber;
use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\Serializer\Filter\PropertyFilter;
use App\ApiPlatform\Filter\EntityFilter;
use App\ApiPlatform\Filter\LikeFilter;
use App\ApiPlatform\Filter\MultiSortFilter;
use App\ApiPlatform\Filter\NumericFilter;
use App\Entity\Contracts\TimeStampableInterface;
use App\Validator\UniqueValidatableInterface;
use Doctrine\DBAL\Types\Types;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\TimestampTrait;
use App\Entity\Parts\Part;
use App\Entity\PriceInformations\Currency;
use App\Validator\Constraints\BigDecimal\BigDecimalPositive;
use App\Validator\Constraints\Selectable;
use App\Helpers\AmountHelper;
use Brick\Math\BigDecimal;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\DiscriminatorMapType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The ProjectBOMEntry class represents an entry in a project's BOM.
 */
#[ORM\HasLifecycleCallbacks]
#[ORM\Entity]
#[ORM\Table('project_bom_entries')]
#[ApiResource(
    operations: [
        new Get(uriTemplate: '/project_bom_entries/{id}.{_format}', security: 'is_granted("read", object)',),
        new GetCollection(uriTemplate: '/project_bom_entries.{_format}', security: 'is_granted("@projects.read") and is_granted("@parts.read")',),
        new Post(uriTemplate: '/project_bom_entries.{_format}', securityPostDenormalize: 'is_granted("create", object)',
            validationContext: ['groups' => ['Default', 'bom_entry_api']]),
        new Patch(uriTemplate: '/project_bom_entries/{id}.{_format}', security: 'is_granted("edit", object)',
            validationContext: ['groups' => ['Default', 'bom_entry_api']]),
        new Delete(uriTemplate: '/project_bom_entries/{id}.{_format}', security: 'is_granted("delete", object)',),
        new GetCollection(
            uriTemplate: '/projects/{id}/bom.{_format}',
            uriVariables: ['id' => new Link(fromProperty: 'bom_entries', fromClass: Project::class)],
            openapi: new Operation(summary: 'Retrieves the BOM entries of the given project.'),
            security: 'is_granted("@projects.read") and is_granted("@parts.read")'
        ),
    ],
    normalizationContext: ['groups' => ['bom_entry:read', 'api:basic:read'], 'openapi_definition_name' => 'Read'],
    denormalizationContext: ['groups' => ['bom_entry:write', 'api:basic:write'], 'openapi_definition_name' => 'Write'],
)]
#[QueryParameter(key: 'properties', filter: new PropertyFilter())]
#[QueryParameter(key: ':property', filter: EntityFilter::class, properties: ['part', 'project'])]
#[QueryParameter(key: ':property', filter: new LikeFilter(), properties: ['name', 'comment', 'mountnames'])]
#[QueryParameter(key: ':property', filter: new ComparisonFilter(new NumericFilter()), properties: ['quantity'])]
#[QueryParameter(key: 'order', filter: new MultiSortFilter(), properties: ['name', 'id', 'addedDate', 'lastModified', 'quantity'])]
//Only for the API, which writes single entries. The forms and imports validate the whole BOM of the project instead
//(see Project::$bom_entries), as a check against the database would fail for entries replaced in the same request.
#[UniqueEntity(fields: ['project', 'part'], message: 'project.bom_entry.part_already_in_bom', errorPath: 'part', groups: ['bom_entry_api'])]
#[DiscriminatorMapType('project_bom_entry', class: AbstractDBElement::class)]
class ProjectBOMEntry extends AbstractDBElement implements UniqueValidatableInterface, TimeStampableInterface
{
    use TimestampTrait;

    #[FiniteNumber(groups: ['Default', 'project_bom'])]
    #[Assert\Positive(groups: ['Default', 'project_bom'])]
    #[ORM\Column(name: 'quantity', type: Types::FLOAT)]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'import', 'simple', 'extended', 'full', 'mcp_project_details:read'])]
    protected float $quantity = 1.0;

    /**
     * @var string A comma separated list of the names, where this parts should be placed
     */
    #[ORM\Column(name: 'mountnames', type: Types::TEXT)]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'import', 'simple', 'extended', 'full', 'mcp_project_details:read'])]
    protected string $mountnames = '';

    /**
     * @var string|null An optional name describing this BOM entry (useful for non-part entries)
     */
    #[Assert\Expression('this.getPart() !== null or this.getName() !== null', message: 'validator.project.bom_entry.name_or_part_needed', groups: ['Default', 'project_bom'])]
    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'import', 'simple', 'extended', 'full', 'mcp_project_details:read'])]
    protected ?string $name = null;

    /**
     * @var string An optional comment for this BOM entry
     */
    #[ORM\Column(type: Types::TEXT)]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'import', 'extended', 'full', 'mcp_project_details:read'])]
    protected string $comment = '';

    /**
     * @var Project|null
     */
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Project::class, inversedBy: 'bom_entries')]
    #[ORM\JoinColumn(name: 'id_device', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['bom_entry:read', 'bom_entry:write', ])]
    protected ?Project $project = null;

    /**
     * @var Part|null The part associated with this
     */
    #[ORM\ManyToOne(targetEntity: Part::class, inversedBy: 'project_bom_entries')]
    #[ORM\JoinColumn(name: 'id_part')]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'full', 'mcp_project_details:read'])]
    protected ?Part $part = null;

    /**
     * @var BigDecimal|null The price of this non-part BOM entry
     */
    #[Assert\AtLeastOneOf([new BigDecimalPositive(), new Assert\IsNull()], groups: ['Default', 'project_bom'])]
    #[ORM\Column(type: 'big_decimal', precision: 11, scale: 5, nullable: true)]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'import', 'extended', 'full', 'mcp_project_details:read'])]
    protected ?BigDecimal $price = null;

    /**
     * @var ?Currency The currency for the price of this non-part BOM entry
     */
    #[ORM\ManyToOne(targetEntity: Currency::class)]
    #[ORM\JoinColumn]
    #[Selectable(groups: ['Default', 'project_bom'])]
    #[Groups(['bom_entry:read', 'bom_entry:write', 'mcp_project_details:read'])]
    protected ?Currency $price_currency = null;

    /**
     * @var Collection<int, PartLotReservation> The reservations made for planned builds against this BOM entry.
     *                      Used only to guard against deleting (or changing the part or project of) a BOM entry that
     *                      still has active reservations.
     */
    #[ORM\OneToMany(targetEntity: PartLotReservation::class, mappedBy: 'bomEntry')]
    protected Collection $reservations;

    public function __construct()
    {
        $this->reservations = new ArrayCollection();
    }

    public function __clone()
    {
        //A copy of a BOM entry must not share the reservations (made by planned builds) of its source entry
        $this->reservations = new ArrayCollection();
        parent::__clone();
    }

    public function getQuantity(): float
    {
        return $this->quantity;
    }

    public function setQuantity(float $quantity): self
    {
        $this->quantity = AmountHelper::round($quantity);
        return $this;
    }

    public function getMountnames(): string
    {
        return $this->mountnames;
    }

    public function setMountnames(string $mountnames): self
    {
        $this->mountnames = $mountnames;
        return $this;
    }

    /**
     * @return string
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * @param  string  $name
     */
    public function setName(?string $name): self
    {
        $this->name = $name;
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

    public function getProject(): ?Project
    {
        return $this->project;
    }

    public function setProject(?Project $project): self
    {
        $this->project = $project;
        return $this;
    }



    public function getPart(): ?Part
    {
        return $this->part;
    }

    public function setPart(?Part $part): self
    {
        $this->part = $part;
        return $this;
    }

    /**
     * Returns the price of this BOM entry, if existing.
     * Prices are only valid on non-Part BOM entries.
     */
    public function getPrice(): ?BigDecimal
    {
        return $this->price;
    }

    /**
     * Sets the price of this BOM entry.
     * Prices are only valid on non-Part BOM entries.
     */
    public function setPrice(?BigDecimal $price): void
    {
        //Only change the object, if the value changes, so that doctrine does not detect it as changed.
        if ($price !== null && $this->price !== null && $price->isEqualTo($this->price)) {
            return;
        }

        $this->price = $price;
    }

    public function getPriceCurrency(): ?Currency
    {
        return $this->price_currency;
    }

    public function setPriceCurrency(?Currency $price_currency): void
    {
        $this->price_currency = $price_currency;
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
     * Checks whether this BOM entry is a part associated BOM entry or not.
     * @return bool True if this BOM entry is a part associated BOM entry, false otherwise.
     */
    public function isPartBomEntry(): bool
    {
        return $this->part instanceof Part;
    }

    #[Assert\Callback(groups: ['Default', 'project_bom'])]
    public function validate(ExecutionContextInterface $context, $payload): void
    {
        //Round quantity to whole numbers, if the part is not a decimal part
        if ($this->part instanceof Part && (!$this->part->getPartUnit() || $this->part->getPartUnit()->isInteger())) {
            $this->quantity = round($this->quantity);
        }
        //Non-Part BOM entries are rounded
        if (!$this->part instanceof Part) {
            $this->quantity = round($this->quantity);
        }

        //Check that every part name in the mountnames list is unique (per bom_entry)
        $mountnames = explode(',', $this->mountnames);
        $mountnames = array_map('trim', $mountnames);
        $uniq_mountnames = array_unique($mountnames);

        //If the number of unique names is not the same as the number of names, there are duplicates
        if (count($mountnames) !== count($uniq_mountnames)) {
            $context->buildViolation('project.bom_entry.mountnames_not_unique')
                ->atPath('mountnames')
                ->addViolation();
        }

        //Check that the number of mountnames is the same as the (rounded) quantity
        if ($this->mountnames !== '' && count($uniq_mountnames) !== (int) round ($this->quantity)) {
            $context->buildViolation('project.bom_entry.mountnames_quantity_mismatch')
                ->atPath('mountnames')
                ->addViolation();
        }

        //Planned builds reserved stock of this entry's part for this project, which must stay the same until they are
        //built or cancelled (otherwise the reserved stock would be blocked for a part or project that does not use it)
        foreach ($this->reservations as $reservation) {
            if ($reservation->getPartLot()->getPart() !== $this->part) {
                $context->buildViolation('project.bom_entry.part_has_reservations')
                    ->atPath('part')
                    ->addViolation();
                break;
            }
        }
        foreach ($this->reservations as $reservation) {
            if ($reservation->getPlannedBuild()->getProject() !== $this->project) {
                $context->buildViolation('project.bom_entry.project_has_reservations')
                    ->atPath('project')
                    ->addViolation();
                break;
            }
        }

        //Prices are only allowed on non-part BOM entries
        if ($this->part instanceof Part && $this->price instanceof BigDecimal) {
            $context->buildViolation('project.bom_entry.price_not_allowed_on_parts')
                ->atPath('price')
                ->addViolation();
        }

        //Check that the part is not the build representation part of this device or one of its parents
        if ($this->part && $this->part->getBuiltProject() instanceof Project) {
            //Get the associated project
            $associated_project = $this->part->getBuiltProject();
            //Check that it is not the same as the current project neither one of its parents
            $current_project = $this->project;
            while ($current_project) {
                if ($associated_project === $current_project) {
                    $context->buildViolation('project.bom_entry.can_not_add_own_builds_part')
                        ->atPath('part')
                        ->addViolation();
                }
                $current_project = $current_project->getParent();
            }

            //Check that the sub project does not (indirectly) use this project again
            if ($this->project instanceof Project && $associated_project !== $this->project
                && $this->isUsedByProject($this->project, $associated_project)) {
                $context->buildViolation('project.bom_entry.circular_builds_part')
                    ->atPath('part')
                    ->addViolation();
            }
        }
    }


    /**
     * Checks whether the BOM of the given project contains the builds part of the searched project, either directly or
     * via the builds parts of other projects.
     */
    private function isUsedByProject(Project $searched, Project $project): bool
    {
        $visited = [];
        $queue = [$project];
        while ($queue !== []) {
            $current = array_pop($queue);
            if (isset($visited[spl_object_id($current)])) {
                continue;
            }
            $visited[spl_object_id($current)] = true;

            foreach ($current->getBomEntries() as $entry) {
                $sub_project = $entry->getPart()?->getBuiltProject();
                if ($sub_project === $searched) {
                    return true;
                }
                if ($sub_project instanceof Project) {
                    $queue[] = $sub_project;
                }
            }
        }

        return false;
    }

    public function getComparableFields(): array
    {
        return [
            'name' => $this->getName(),
            'part' => $this->getPart()?->getID(),
        ];
    }
}
