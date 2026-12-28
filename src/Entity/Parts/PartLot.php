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

namespace App\Entity\Parts;

use App\Validator\Constraints\FiniteNumber;
use ApiPlatform\Doctrine\Common\Filter\DateFilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\Serializer\Filter\PropertyFilter;
use App\ApiPlatform\Filter\EntityFilter;
use App\ApiPlatform\Filter\LikeFilter;
use App\ApiPlatform\Filter\MultiSortFilter;
use App\ApiPlatform\Filter\NumericFilter;
use App\ApiResource\PartLotStock\AddStockInput;
use App\ApiResource\PartLotStock\MoveStockInput;
use App\ApiResource\PartLotStock\StocktakeInput;
use App\ApiResource\PartLotStock\WithdrawStockInput;
use App\State\PartLotStockProcessor;
use App\Validator\Constraints\Year2038BugWorkaround;
use Doctrine\DBAL\Types\Types;
use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\TimestampTrait;
use App\Entity\Contracts\NamedElementInterface;
use App\Entity\Contracts\TimeStampableInterface;
use App\Entity\UserSystem\User;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Validator\Constraints\Selectable;
use App\Validator\Constraints\UniqueEntityIgnoringOrphans;
use App\Validator\Constraints\ValidPartLot;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use App\EntityListeners\TreeCacheInvalidationListener;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\DiscriminatorMapType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * This entity describes a lot where parts can be stored.
 * It is the connection between a part and its store locations.
 *
 * @see \App\Tests\Entity\Parts\PartLotTest
 */
#[ORM\Entity]
#[ORM\EntityListeners([TreeCacheInvalidationListener::class])]
#[ORM\HasLifecycleCallbacks]
#[ORM\Table(name: 'part_lots')]
#[ORM\Index(name: 'part_lots_idx_instock_un_expiration_id_part', columns: ['instock_unknown', 'expiration_date', 'id_part'])]
#[ORM\Index(name: 'part_lots_idx_needs_refill', columns: ['needs_refill'])]
#[ORM\Index(name: 'part_lots_idx_barcode', columns: ['vendor_barcode'], options: ['lengths' => [100]])]
#[ValidPartLot]
#[UniqueEntityIgnoringOrphans(fields: ['user_barcode'], ownerField: 'part', message: 'validator.part_lot.vendor_barcode_must_be_unique')]
#[ApiResource(
    operations: [
        new Get(security: 'is_granted("read", object)'),
        new GetCollection(security: 'is_granted("@parts.read")'),
        new Post(securityPostDenormalize: 'is_granted("create", object)'),
        new Patch(security: 'is_granted("edit", object)'),
        new Delete(security: 'is_granted("delete", object)'),
        //API Platform does not answer POST requests for unknown lots with 404 itself, this is done by the processor
        new Post(
            uriTemplate: '/part_lots/{id}/withdraw.{_format}',
            status: 200, //Nothing is created
            openapi: new Operation(
                responses: ['409' => new Response(description: 'Not enough stock is available, or the stock of the part lot is unknown')],
                summary: 'Withdraw stock from a part lot',
                description: 'Removes the given amount from the part lot. Stock which is reserved for planned builds can not be withdrawn.',
            ),
            denormalizationContext: [], //The groups of the part lot do not apply to the input
            security: 'object === null or (is_granted("read", object) and is_granted("withdraw", object))',
            input: WithdrawStockInput::class,
            read: true,
            processor: PartLotStockProcessor::class,
        ),
        new Post(
            uriTemplate: '/part_lots/{id}/add.{_format}',
            status: 200, //Nothing is created
            openapi: new Operation(
                responses: ['409' => new Response(description: 'The storage location is marked as full, or the stock of the part lot is unknown')],
                summary: 'Add stock to a part lot',
                description: 'Adds the given amount to the part lot.',
            ),
            denormalizationContext: [], //The groups of the part lot do not apply to the input
            security: 'object === null or (is_granted("read", object) and is_granted("add", object))',
            input: AddStockInput::class,
            read: true,
            processor: PartLotStockProcessor::class,
        ),
        new Post(
            uriTemplate: '/part_lots/{id}/move.{_format}',
            status: 200, //Nothing is created
            openapi: new Operation(
                responses: ['409' => new Response(description: 'Not enough stock is available, the target can not be used, or the stock of a part lot is unknown')],
                summary: 'Move stock to another part lot',
                description: 'Moves the given amount from this part lot to another part lot of the same part. Stock which is reserved for planned builds can not be moved. Returns the part lot the stock was taken from.',
            ),
            denormalizationContext: [], //The groups of the part lot do not apply to the input
            security: 'object === null or (is_granted("read", object) and is_granted("move", object))',
            input: MoveStockInput::class,
            read: true,
            processor: PartLotStockProcessor::class,
        ),
        new Post(
            uriTemplate: '/part_lots/{id}/stocktake.{_format}',
            status: 200, //Nothing is created
            openapi: new Operation(
                responses: ['409' => new Response(description: 'The part lot was deleted in the meantime')],
                summary: 'Perform a stocktake on a part lot',
                description: 'Sets the stock of the part lot to the amount, which was actually counted. The stock is not unknown afterwards.',
            ),
            denormalizationContext: [], //The groups of the part lot do not apply to the input
            security: 'object === null or (is_granted("read", object) and is_granted("stocktake", object))',
            input: StocktakeInput::class,
            read: true,
            processor: PartLotStockProcessor::class,
        ),
    ],
    //Own schema names: the schemas embedded in other resources (e.g. parts) use the same groups minus the
    //standalone ones and would otherwise overwrite the docs of this resource's own endpoints
    normalizationContext: ['groups' => ['part_lot:read', 'part_lot:read:standalone',  'api:basic:read', 'pricedetail:read'], 'openapi_definition_name' => 'Standalone-Read'],
    denormalizationContext: ['groups' => ['part_lot:write', 'part_lot:write:standalone', 'api:basic:write'], 'openapi_definition_name' => 'Standalone-Write'],
)]
#[QueryParameter(key: 'properties', filter: new PropertyFilter())]
#[QueryParameter(key: ':property', filter: EntityFilter::class, properties: ['part', 'storage_location'])]
#[QueryParameter(key: ':property', filter: new LikeFilter(), properties: ['description', 'comment', 'user_barcode'])]
#[QueryParameter(key: ':property', filter: new DateFilter(), properties: ['expiration_date', 'last_stocktake_at', 'lastModified', 'addedDate'], filterContext: DateFilterInterface::EXCLUDE_NULL)]
#[QueryParameter(key: ':property', filter: new ExactFilter(), properties: ['instock_unknown', 'needs_refill'], castToArray: false, castToNativeType: true, schema: ['type' => 'boolean'])]
#[QueryParameter(key: ':property', filter: new ComparisonFilter(new NumericFilter()), properties: ['amount'])]
#[QueryParameter(key: 'order', filter: new MultiSortFilter(), properties: ['description', 'comment', 'addedDate', 'lastModified'])]
#[DiscriminatorMapType('part_lot', class: AbstractDBElement::class)]
class PartLot extends AbstractDBElement implements TimeStampableInterface, NamedElementInterface
{
    /**
     * The number of decimal places that reserved and available amounts are rounded to, to get rid of floating point
     * noise. Amounts are never entered with that many decimals (same precision as ProjectBuildRequest).
     */
    public const AMOUNT_PRECISION = 10;

    use TimestampTrait;

    /**
     * @var string A short description about this lot, shown in table
     */
    #[Groups(['simple', 'extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column(type: Types::TEXT)]
    protected string $description = '';

    /**
     * @var string a comment stored with this lot
     */
    #[Groups(['full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column(type: Types::TEXT)]
    protected string $comment = '';

    /**
     * @var \DateTimeImmutable|null Set a time until when the lot must be used.
     *                Set to null, if the lot can be used indefinitely.
     */
    #[Groups(['extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column(name: 'expiration_date', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Year2038BugWorkaround]
    protected ?\DateTimeImmutable $expiration_date = null;

    /**
     * @var StorageLocation|null The storelocation of this lot
     */
    #[Groups(['simple', 'extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\ManyToOne(targetEntity: StorageLocation::class, fetch: 'EAGER')]
    #[ORM\JoinColumn(name: 'id_store_location')]
    #[Selectable]
    protected ?StorageLocation $storage_location = null;

    /**
     * @var bool If this is set to true, the instock amount is marked as not known
     */
    #[Groups(['simple', 'extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column(type: Types::BOOLEAN)]
    protected bool $instock_unknown = false;

    /**
     * @var float The amount of parts in this lot. For integer-quantities this value is rounded to the next integer.
     */
    #[FiniteNumber]
    #[Assert\PositiveOrZero]
    #[Groups(['simple', 'extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column(type: Types::FLOAT)]
    protected float $amount = 0.0;

    /**
     * @var bool determines if this lot was manually marked for refilling
     */
    #[Groups(['extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column(type: Types::BOOLEAN)]
    protected bool $needs_refill = false;

    /**
     * @var Part|null The part that is stored in this lot
     */
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Part::class, inversedBy: 'partLots')]
    #[ORM\JoinColumn(name: 'id_part', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['part_lot:read:standalone', 'part_lot:write:standalone'])]
    #[ApiProperty(writableLink: false)]
    protected ?Part $part = null;

    /**
     * @var User|null The owner of this part lot
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'id_owner', onDelete: 'SET NULL')]
    #[Groups(['part_lot:read', 'part_lot:write'])]
    #[ApiProperty(writableLink: false)]
    protected ?User $owner = null;

    /**
     * @var string|null The content of the barcode of this part lot (e.g. a barcode on the package put by the vendor)
     */
    #[ORM\Column(name: "vendor_barcode", type: Types::TEXT, nullable: true)]
    #[Groups(['part_lot:read', 'part_lot:write'])]
    protected ?string $user_barcode = null;

    /**
     * @var \DateTimeImmutable|null The date when the last stocktake was performed for this part lot. Set to null, if no stocktake was performed yet.
     */
    #[Groups(['extended', 'full', 'import', 'part_lot:read', 'part_lot:write'])]
    #[ORM\Column( type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Year2038BugWorkaround]
    protected ?\DateTimeImmutable $last_stocktake_at = null;

    /**
     * @var Collection<int, PartLotReservation> The reservations made against this lot by planned builds.
     *                      This is the sole source of truth for the reserved amount - see getReservedAmount().
     *                      They are loaded eagerly (for all lots loaded at once, in one query), as the reserved and
     *                      available amounts are shown wherever lots are shown (e.g. in API responses).
     */
    #[ORM\OneToMany(targetEntity: PartLotReservation::class, mappedBy: 'partLot', fetch: 'EAGER')]
    protected Collection $reservations;

    public function __construct()
    {
        $this->reservations = new ArrayCollection();
    }

    public function __clone()
    {
        if ($this->id) {
            $this->addedDate = null;
        }
        //A copy of a lot must not share the reservations (made by planned builds) of its source lot
        $this->reservations = new ArrayCollection();
        parent::__clone();
    }

    /**
     * Check if the current part lot is expired.
     * This is the case, if the expiration date is greater the current date.
     *
     * @return bool|null True, if the part lot is expired. Returns null, if no expiration date was set.
     *
     */
    public function isExpired(): ?bool
    {
        if (!$this->expiration_date instanceof \DateTimeInterface) {
            return null;
        }

        //Check if the expiration date is bigger then current time
        return $this->expiration_date < new \DateTimeImmutable('now');
    }

    /**
     * Gets the description of the part lot. Similar to a "name" of the part lot.
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * Sets the description of the part lot.
     */
    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * Gets the comment for this part lot.
     */
    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * Sets the comment for this part lot.
     */
    public function setComment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Gets the expiration date for the part lot. Returns null, if no expiration date was set.
     */
    public function getExpirationDate(): ?\DateTimeImmutable
    {
        return $this->expiration_date;
    }

    /**
     * Sets the expiration date for the part lot. Set to null, if the part lot does not expire.
     *
     *
     */
    public function setExpirationDate(?\DateTimeImmutable $expiration_date): self
    {
        $this->expiration_date = $expiration_date;

        return $this;
    }

    /**
     * Gets the storage location, where this part lot is stored.
     *
     * @return StorageLocation|null The store location where this part is stored
     */
    public function getStorageLocation(): ?StorageLocation
    {
        return $this->storage_location;
    }

    /**
     * Sets the storage location, where this part lot is stored.
     */
    public function setStorageLocation(?StorageLocation $storage_location): self
    {
        $this->storage_location = $storage_location;

        return $this;
    }

    /**
     * Return the part that is stored in this part lot.
     */
    public function getPart(): ?Part
    {
        return $this->part;
    }

    /**
     * Sets the part that is stored in this part lot.
     */
    public function setPart(Part $part): self
    {
        $this->part = $part;

        return $this;
    }

    /**
     * Checks if the instock value in the part lot is unknown.
     */
    public function isInstockUnknown(): bool
    {
        return $this->instock_unknown;
    }

    /**
     * Set the unknown instock status of this part lot.
     */
    public function setInstockUnknown(bool $instock_unknown): self
    {
        $this->instock_unknown = $instock_unknown;

        return $this;
    }

    public function getAmount(): float
    {
        if ($this->part instanceof Part && !$this->part->useFloatAmount()) {
            return round($this->amount);
        }

        return $this->amount;
    }

    /**
     * Sets the amount of parts in the part lot.
     * If null is passed, amount will be set to unknown.
     *
     * @return $this
     */
    public function setAmount(?float $new_amount): self
    {
        //Treat null like unknown amount
        if (null === $new_amount) {
            $this->instock_unknown = true;
            $new_amount = 0.0;
        }

        $this->amount = $new_amount;

        return $this;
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
     * Returns the amount of this lot that is currently reserved for planned builds (sum of all reservations).
     * For integer-quantities parts this value is rounded to the next integer, just like getAmount(). Otherwise it is
     * rounded to AMOUNT_PRECISION decimals, to get rid of floating point noise (e.g. 0.1 + 0.2 = 0.30000000000000004).
     */
    #[Groups(['simple', 'extended', 'full', 'part_lot:read'])]
    #[SerializedName('reserved_amount')]
    public function getReservedAmount(): float
    {
        $sum = 0.0;
        foreach ($this->reservations as $reservation) {
            $sum += $reservation->getAmount();
        }

        if ($this->part instanceof Part && !$this->part->useFloatAmount()) {
            return round($sum);
        }

        return round($sum, self::AMOUNT_PRECISION);
    }

    /**
     * Returns the amount of this lot that is not reserved for any planned build, i.e. the amount that can
     * actually be withdrawn or moved. This can become negative if a stocktake reduced the amount below what is
     * currently reserved, which marks the lot as over-committed. Use getWithdrawableAmount() for the amount that can
     * actually be withdrawn or reserved.
     */
    #[Groups(['simple', 'extended', 'full', 'part_lot:read'])]
    #[SerializedName('available_amount')]
    public function getAvailableAmount(): float
    {
        //Rounded, so that floating point noise (e.g. 0.3 - 0.1 = 0.19999999999999998) does not make the amount that is
        //shown (and prefilled in forms) unavailable, or a fully reserved lot look over-committed
        return round($this->getAmount() - $this->getReservedAmount(), self::AMOUNT_PRECISION);
    }

    /**
     * Returns the amount of this lot that can actually be withdrawn or reserved right now. Unlike getAvailableAmount(),
     * this is never negative: an over-committed lot (reserved more than it contains) simply has nothing to offer.
     */
    public function getWithdrawableAmount(): float
    {
        return max(0.0, $this->getAvailableAmount());
    }

    public function isNeedsRefill(): bool
    {
        return $this->needs_refill;
    }

    public function setNeedsRefill(bool $needs_refill): self
    {
        $this->needs_refill = $needs_refill;

        return $this;
    }

    /**
     * Returns the owner of this part lot.
     */
    public function getOwner(): ?User
    {
        return $this->owner;
    }

    /**
     * Sets the owner of this part lot.
     */
    public function setOwner(?User $owner): self
    {
        $this->owner = $owner;
        return $this;
    }

    public function getName(): string
    {
        return $this->description;
    }

    /**
     * The content of the barcode of this part lot (e.g. a barcode on the package put by the vendor), or
     * null if no barcode is set.
     * @return string|null
     */
    public function getUserBarcode(): ?string
    {
        return $this->user_barcode;
    }

    /**
     * Set the content of the barcode of this part lot (e.g. a barcode on the package put by the vendor).
     * @param  string|null  $user_barcode
     * @return $this
     */
    public function setUserBarcode(?string $user_barcode): self
    {
        $this->user_barcode = $user_barcode;
        return $this;
    }

    /**
     * Returns the date when the last stocktake was performed for this part lot. Returns null, if no stocktake was performed yet.
     * @return \DateTimeImmutable|null
     */
    public function getLastStocktakeAt(): ?\DateTimeImmutable
    {
        return $this->last_stocktake_at;
    }

    /**
     * Sets the date when the last stocktake was performed for this part lot. Set to null, if no stocktake was performed yet.
     * @param  \DateTimeImmutable|null  $last_stocktake_at
     * @return $this
     */
    public function setLastStocktakeAt(?\DateTimeImmutable $last_stocktake_at): self
    {
        $this->last_stocktake_at = $last_stocktake_at;
        return $this;
    }



    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context, $payload): void
    {
        //Stock reserved for planned builds must stay with the part it was reserved for (the part of the BOM entry)
        foreach ($this->reservations as $reservation) {
            if ($reservation->getBomEntry()->getPart() !== $this->part) {
                $context->buildViolation('validator.part_lot.part_has_reservations')
                    ->atPath('part')
                    ->addViolation();
                break;
            }
        }

        //Ensure that the owner is not the anonymous user
        if ($this->getOwner() && $this->getOwner()->isAnonymousUser()) {
            $context->buildViolation('validator.part_lot.owner_must_not_be_anonymous')
                ->atPath('owner')
                ->addViolation();
        }

        //When the storage location sets the owner must match, the part lot owner must match the storage location owner
        if ($this->getStorageLocation() && $this->getStorageLocation()->isPartOwnerMustMatch()
            && $this->getStorageLocation()->getOwner() && $this->getOwner() && ($this->getOwner() !== $this->getStorageLocation()->getOwner()
                && $this->owner->getID() !== $this->getStorageLocation()->getOwner()->getID())) {
            $context->buildViolation('validator.part_lot.owner_must_match_storage_location_owner')
                ->setParameter('%owner_name%', $this->getStorageLocation()->getOwner()->getFullName(true))
                ->atPath('owner')
                ->addViolation();
        }
    }
}
