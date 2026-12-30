<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\DataTables\Filters;

use App\DataTables\Filters\Constraints\AbstractConstraint;
use App\DataTables\Filters\Constraints\BooleanConstraint;
use App\DataTables\Filters\Constraints\ChoiceConstraint;
use App\DataTables\Filters\Constraints\DateTimeConstraint;
use App\DataTables\Filters\Constraints\EntityConstraint;
use App\DataTables\Filters\Constraints\IntConstraint;
use App\DataTables\Filters\Constraints\NumberConstraint;
use App\DataTables\Filters\Constraints\Part\BulkImportJobExistsConstraint;
use App\DataTables\Filters\Constraints\Part\BulkImportJobStatusConstraint;
use App\DataTables\Filters\Constraints\Part\BulkImportPartStatusConstraint;
use App\DataTables\Filters\Constraints\Part\LessThanDesiredConstraint;
use App\DataTables\Filters\Constraints\Part\ParameterConstraint;
use App\DataTables\Filters\Constraints\Part\TagsConstraint;
use App\DataTables\Filters\Constraints\TextConstraint;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\PartCustomState;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\Trees\NodesListBuilder;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * The filter of the part lists. It holds the state of one filtering, so it is a non-shared service: every time it is
 * retrieved from the container, a new instance is created. Do not inject it into the constructor of a long-living
 * service; inject a closure instead (#[AutowireServiceClosure(PartFilter::class)]) and call it for each filter you need.
 */
#[Autoconfigure(shared: false)]
class PartFilter implements NormalizableFilterInterface
{
    /**
     * The version of the normalized form of this filter (see toNormalized()). Increase it, when a constraint is renamed
     * or its normalized form is changed, and convert the data of the older versions in migrateNormalizedConstraints().
     */
    public const NORMALIZED_VERSION = 1;

    use CompoundFilterTrait;
    use NormalizableFilterTrait;

    public readonly IntConstraint $dbId;
    public readonly TextConstraint $ipn;
    public readonly TextConstraint $name;
    public readonly TextConstraint $description;
    public readonly TextConstraint $comment;
    public readonly TagsConstraint $tags;
    public readonly NumberConstraint $minAmount;
    public readonly BooleanConstraint $favorite;
    public readonly BooleanConstraint $needsReview;
    public readonly NumberConstraint $mass;
    public readonly TextConstraint $gtin;
    public readonly DateTimeConstraint $lastModified;
    public readonly DateTimeConstraint $addedDate;
    public readonly EntityConstraint $category;
    public readonly EntityConstraint $footprint;
    public readonly EntityConstraint $manufacturer;
    public readonly ChoiceConstraint $manufacturing_status;
    public readonly EntityConstraint $supplier;
    public readonly IntConstraint $orderdetailsCount;
    public readonly BooleanConstraint $obsolete;
    public readonly EntityConstraint $storelocation;
    public readonly IntConstraint $lotCount;
    public readonly NumberConstraint $amountSum;
    public readonly LessThanDesiredConstraint $lessThanDesired;

    public readonly BooleanConstraint $lotNeedsRefill;
    public readonly TextConstraint $lotDescription;
    public readonly BooleanConstraint $lotUnknownAmount;
    public readonly DateTimeConstraint $lotExpirationDate;
    public readonly EntityConstraint $lotOwner;

    public readonly EntityConstraint $measurementUnit;
    public readonly EntityConstraint $partCustomState;
    public readonly TextConstraint $manufacturer_product_url;
    public readonly TextConstraint $manufacturer_product_number;
    public readonly IntConstraint $attachmentsCount;
    public readonly EntityConstraint $attachmentType;
    public readonly TextConstraint $attachmentName;

    /** @var ArrayCollection<int, ParameterConstraint> */
    public readonly ArrayCollection $parameters;
    public readonly IntConstraint $parametersCount;

    /*************************************************
     * Project tab
     *************************************************/

    public readonly EntityConstraint $project;
    public readonly NumberConstraint $bomQuantity;
    public readonly TextConstraint $bomName;
    public readonly TextConstraint $bomComment;

    /*************************************************
     * Bulk Import Job tab
     *************************************************/

    public readonly BulkImportJobExistsConstraint $inBulkImportJob;
    public readonly BulkImportJobStatusConstraint $bulkImportJobStatus;
    public readonly BulkImportPartStatusConstraint $bulkImportPartStatus;

    public function __construct(NodesListBuilder $nodesListBuilder, EntityManagerInterface $entityManager)
    {
        //Must be done for every new set of attachment filters, to ensure deterministic parameter names.
        AbstractConstraint::resetParameterCounter();

        $this->name = new TextConstraint('part.name');
        $this->description = new TextConstraint('part.description');
        $this->comment = new TextConstraint('part.comment');
        $this->category = new EntityConstraint($nodesListBuilder, Category::class, 'part.category', entityManager: $entityManager);
        $this->footprint = new EntityConstraint($nodesListBuilder, Footprint::class, 'part.footprint', entityManager: $entityManager);
        $this->tags = new TagsConstraint('part.tagEntities');

        $this->favorite = new BooleanConstraint('part.favorite');
        $this->needsReview = new BooleanConstraint('part.needs_review');
        $this->measurementUnit = new EntityConstraint($nodesListBuilder, MeasurementUnit::class, 'part.partUnit', entityManager: $entityManager);
        $this->partCustomState = new EntityConstraint($nodesListBuilder, PartCustomState::class, 'part.partCustomState', entityManager: $entityManager);
        $this->mass = new NumberConstraint('part.mass');
        $this->gtin = new TextConstraint('part.gtin');
        $this->dbId = new IntConstraint('part.id');
        $this->ipn = new TextConstraint('part.ipn');
        $this->addedDate = new DateTimeConstraint('part.addedDate');
        $this->lastModified = new DateTimeConstraint('part.lastModified');

        $this->minAmount = new NumberConstraint('part.minamount');
        //Rounded, so that floating point noise of the sum (e.g. 0.1 + 0.2 is not exactly 0.3) does not matter
        $this->amountSum = (new NumberConstraint('ROUND_AMOUNT((
                    SELECT COALESCE(SUM(__partLot.amount), 0.0)
                    FROM ' . PartLot::class . ' __partLot
                    WHERE __partLot.part = part.id
                    AND __partLot.instock_unknown = false
                    AND (__partLot.expiration_date IS NULL OR __partLot.expiration_date > CURRENT_DATE())
                ))', identifier: "amountSumWhere"));
        $this->lotCount = self::createCountConstraint('lotCount', PartLot::class, 'part');
        $this->lessThanDesired = new LessThanDesiredConstraint();

        $this->storelocation = (new EntityConstraint($nodesListBuilder, StorageLocation::class, '_partLots.storage_location', entityManager: $entityManager))
            ->setCollectionRelation(PartLot::class, 'part', 'storage_location');
        $this->lotNeedsRefill = new BooleanConstraint('_partLots.needs_refill');
        $this->lotUnknownAmount = new BooleanConstraint('_partLots.instock_unknown');
        $this->lotExpirationDate = new DateTimeConstraint('_partLots.expiration_date', dateOnly: true);
        $this->lotDescription = new TextConstraint('_partLots.description');
        $this->lotOwner = (new EntityConstraint($nodesListBuilder, User::class, '_partLots.owner', entityManager: $entityManager))
            ->setCollectionRelation(PartLot::class, 'part', 'owner');

        $this->manufacturer = new EntityConstraint($nodesListBuilder, Manufacturer::class, 'part.manufacturer', entityManager: $entityManager);
        $this->manufacturer_product_number = new TextConstraint('part.manufacturer_product_number');
        $this->manufacturer_product_url = new TextConstraint('part.manufacturer_product_url');
        $this->manufacturing_status = new ChoiceConstraint('part.manufacturing_status');

        $this->attachmentsCount = self::createCountConstraint('attachmentsCount', PartAttachment::class, 'element');
        $this->attachmentType = (new EntityConstraint($nodesListBuilder, AttachmentType::class, '_attachments.attachment_type', entityManager: $entityManager))
            ->setCollectionRelation(PartAttachment::class, 'element', 'attachment_type');
        $this->attachmentName = new TextConstraint('_attachments.name');

        $this->supplier = (new EntityConstraint($nodesListBuilder, Supplier::class, '_orderdetails.supplier', entityManager: $entityManager))
            ->setCollectionRelation(Orderdetail::class, 'part', 'supplier');
        $this->orderdetailsCount = self::createCountConstraint('orderdetailsCount', Orderdetail::class, 'part');
        $this->obsolete = new BooleanConstraint('_orderdetails.obsolete');

        $this->parameters = new ArrayCollection();
        $this->parametersCount = self::createCountConstraint('parametersCount', PartParameter::class, 'element');

        $this->project = (new EntityConstraint($nodesListBuilder, Project::class, '_projectBomEntries.project', entityManager: $entityManager))
            ->setCollectionRelation(ProjectBOMEntry::class, 'part', 'project');
        $this->bomQuantity = new NumberConstraint('_projectBomEntries.quantity');
        $this->bomName = new TextConstraint('_projectBomEntries.name');
        $this->bomComment = new TextConstraint('_projectBomEntries.comment');

        // Bulk Import Job filters
        $this->inBulkImportJob = new BulkImportJobExistsConstraint();
        $this->bulkImportJobStatus = new BulkImportJobStatusConstraint();
        $this->bulkImportPartStatus = new BulkImportPartStatusConstraint();

    }

    /**
     * Creates a constraint for the number of elements in a collection of the part. The elements are counted in a
     * subquery, as the joins of other filters and columns would multiply or restrict the counted rows.
     * @param  class-string  $class The class of the elements
     * @param  string  $field The field of the elements, which contains the part
     */
    private static function createCountConstraint(string $name, string $class, string $field): IntConstraint
    {
        $alias = '__'.$name;

        return new IntConstraint("(SELECT COUNT($alias.id) FROM $class $alias WHERE $alias.$field = part.id)", $name.'Where');
    }

    public function getNormalizedVersion(): int
    {
        return self::NORMALIZED_VERSION;
    }

    /**
     * The parameter constraints are stored as a list under the name "parameters".
     */
    protected function normalizeCustomConstraints(): array
    {
        if ($this->parameters->isEmpty()) {
            return [];
        }

        return ['parameters' => array_values(array_map(
            static fn(ParameterConstraint $parameter): array => $parameter->toNormalized(),
            $this->parameters->toArray()))];
    }

    protected function restoreCustomConstraint(string $name, array $data): bool
    {
        if ($name !== 'parameters') {
            return false;
        }

        $this->restoreParameters($data);
        return true;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function restoreParameters(array $data): void
    {
        $parameters = [];
        foreach ($data as $parameterData) {
            if (!is_array($parameterData)) {
                throw new \InvalidArgumentException('A normalized parameter constraint must be an array!');
            }
            $parameter = new ParameterConstraint();
            $parameter->fromNormalized($parameterData);
            $parameters[] = $parameter;
        }

        $this->parameters->clear();
        foreach ($parameters as $parameter) {
            $this->parameters->add($parameter);
        }
    }

    public function apply(QueryBuilder $queryBuilder): void
    {
        $this->applyAllChildFilters($queryBuilder);
    }
}
